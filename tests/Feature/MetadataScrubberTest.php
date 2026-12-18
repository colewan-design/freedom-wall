<?php

namespace Tests\Feature;

use App\Models\Submission;
use App\Services\Media\MetadataScrubber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/** Uploaded photos and videos lose their location and camera details before anyone can download them. */
class MetadataScrubberTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'SECRET-GPS-CAM';

    public function test_a_jpeg_loses_exif_xmp_comments_and_trailers_but_keeps_its_orientation_and_pixels(): void
    {
        $original = $this->jpegWithMetadata(orientation: 6);
        $path = $this->tempFile($original, 'jpg');

        (new MetadataScrubber)->scrub($path);
        $clean = file_get_contents($path);

        $this->assertStringNotContainsString(self::SECRET, $clean);
        $this->assertStringNotContainsString('xmpmeta', $clean);
        $this->assertStringNotContainsString('a comment', $clean);
        $this->assertStringNotContainsString('MOTION-PHOTO-TRAILER', $clean);
        $this->assertStringEndsWith("\xFF\xD9", $clean);

        $exif = exif_read_data($path);
        $this->assertSame(6, $exif['Orientation']);
        $this->assertArrayNotHasKey('Make', $exif);

        // Not re-encoded: the image data is byte for byte the same.
        $this->assertSame($this->scanData($original), $this->scanData($clean));
        $this->assertNotFalse(imagecreatefromstring($clean));
    }

    public function test_an_upright_jpeg_carries_no_exif_at_all(): void
    {
        $path = $this->tempFile($this->jpegWithMetadata(orientation: 1), 'jpg');

        (new MetadataScrubber)->scrub($path);

        $this->assertStringNotContainsString('Exif', file_get_contents($path));
        $this->assertStringStartsWith("\xFF\xD8\xFF\xE0", file_get_contents($path), 'JFIF still first');
    }

    public function test_a_png_loses_its_text_and_exif_chunks(): void
    {
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        // Insert tEXt and eXIf chunks straight after IHDR (8-byte signature + 25-byte IHDR).
        $png = substr($png, 0, 33).$this->pngChunk('tEXt', 'Comment'."\0".self::SECRET).$this->pngChunk('eXIf', 'II*'.self::SECRET).substr($png, 33);
        $path = $this->tempFile($png, 'png');

        (new MetadataScrubber)->scrub($path);
        $clean = file_get_contents($path);

        $this->assertStringNotContainsString(self::SECRET, $clean);
        $this->assertNotFalse(imagecreatefromstring($clean));
    }

    public function test_a_webp_loses_its_exif_chunk_and_flag(): void
    {
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagewebp($image);
        $simple = ob_get_clean();
        $vp8 = substr($simple, 12); // the VP8 chunk GD wrote
        $vp8x = 'VP8X'.pack('V', 10).chr(0x08)."\0\0\0".substr(pack('V', 7), 0, 3).substr(pack('V', 7), 0, 3);
        $exifPayload = 'II*'.self::SECRET;
        $exif = 'EXIF'.pack('V', strlen($exifPayload)).$exifPayload.(strlen($exifPayload) % 2 ? "\0" : '');
        $chunks = $vp8x.$vp8.$exif;
        $path = $this->tempFile('RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks, 'webp');

        (new MetadataScrubber)->scrub($path);
        $clean = file_get_contents($path);

        $this->assertStringNotContainsString(self::SECRET, $clean);
        $this->assertSame(0, ord($clean[20]) & 0x08, 'EXIF flag cleared');
        $this->assertSame(strlen($clean) - 8, unpack('V', substr($clean, 4, 4))[1], 'RIFF size matches');
        $this->assertNotFalse(imagecreatefromstring($clean));
    }

    public function test_a_video_loses_its_location_and_title(): void
    {
        $ffmpeg = (new ExecutableFinder)->find('ffmpeg', null, ['/usr/local/bin', '/usr/bin']);
        if ($ffmpeg === null) {
            $this->markTestSkipped('ffmpeg is not installed here.');
        }

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('fw-video-').'.mp4';
        Process::run([
            $ffmpeg, '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc=duration=1:size=64x64:rate=10',
            '-metadata', 'title='.self::SECRET, '-metadata', 'location=+14.5995+120.9842/',
            '-c:v', 'mpeg4', $path,
        ])->throw();
        $this->assertStringContainsString(self::SECRET, file_get_contents($path), 'fixture carries the metadata');

        (new MetadataScrubber)->scrub($path);
        $clean = file_get_contents($path);

        $this->assertStringNotContainsString(self::SECRET, $clean);
        $this->assertStringNotContainsString('+14.5995', $clean);
        $this->assertGreaterThan(1000, strlen($clean), 'the video itself is still there');
        @unlink($path);
    }

    public function test_a_wall_upload_is_stored_without_its_metadata(): void
    {
        Storage::fake('public');

        $this->post('/submissions', [
            'content' => 'Fog over the oval this morning.',
            'category' => 'confessions',
            'images' => [UploadedFile::fake()->createWithContent('photo.jpg', $this->jpegWithMetadata(orientation: 6))],
        ])->assertRedirect(route('wall'));

        $stored = Submission::query()->sole()->images[0];
        $relative = preg_replace('#^.*/storage/#', '', $stored);

        $this->assertStringNotContainsString(self::SECRET, Storage::disk('public')->get($relative));
    }

    public function test_the_backfill_cleans_old_uploads_and_its_dry_run_touches_nothing(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('uploads/old.jpg', $this->jpegWithMetadata(orientation: 1));
        Storage::disk('public')->put('uploads/notes.txt', 'not media');

        $this->artisan('media:scrub', ['--dry-run' => true])
            ->expectsOutput('would clean uploads/old.jpg')
            ->expectsOutput('Would clean 1 of 2 files.')
            ->assertSuccessful();
        $this->assertStringContainsString(self::SECRET, Storage::disk('public')->get('uploads/old.jpg'));

        $this->artisan('media:scrub')->expectsOutput('Cleaned 1 of 2 files.')->assertSuccessful();
        $this->assertStringNotContainsString(self::SECRET, Storage::disk('public')->get('uploads/old.jpg'));
    }

    public function test_unreadable_or_unknown_files_are_left_alone(): void
    {
        $text = $this->tempFile('just some text', 'txt');
        $broken = $this->tempFile("\xFF\xD8\xFF\xE1\x00\x10Exif", 'jpg');

        (new MetadataScrubber)->scrub($text);
        (new MetadataScrubber)->scrub($broken);

        $this->assertSame('just some text', file_get_contents($text));
        $this->assertSame("\xFF\xD8\xFF\xE1\x00\x10Exif", file_get_contents($broken));
    }

    // --- Fixtures ----------------------------------------------------------------

    /** A real GD JPEG with an EXIF (Make + Orientation), XMP and comment segment, and a trailer after the image. */
    private function jpegWithMetadata(int $orientation): string
    {
        $image = imagecreatetruecolor(16, 8);
        imagefilledrectangle($image, 0, 0, 7, 7, imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = ob_get_clean();

        // Little-endian TIFF: IFD0 at 8 with Make (ASCII, stored at offset 38) and Orientation.
        $make = self::SECRET."\0";
        $tiff = "II\x2A\x00".pack('V', 8)
            .pack('v', 2)
            .pack('vvVV', 0x010F, 2, strlen($make), 38)
            .pack('vvV', 0x0112, 3, 1).pack('v', $orientation)."\0\0"
            .pack('V', 0)
            .$make;
        $exif = $this->segment(0xE1, "Exif\0\0".$tiff);
        $xmp = $this->segment(0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta>".self::SECRET.'</x:xmpmeta>');
        $comment = $this->segment(0xFE, 'a comment');

        // GD writes SOI then JFIF APP0; slot the metadata in after APP0.
        $app0Length = unpack('n', substr($jpeg, 4, 2))[1];
        $afterApp0 = 4 + $app0Length;

        return substr($jpeg, 0, $afterApp0).$exif.$xmp.$comment.substr($jpeg, $afterApp0).'MOTION-PHOTO-TRAILER';
    }

    private function segment(int $marker, string $payload): string
    {
        return "\xFF".chr($marker).pack('n', strlen($payload) + 2).$payload;
    }

    private function scanData(string $jpeg): string
    {
        $start = strpos($jpeg, "\xFF\xDA");
        $end = strpos($jpeg, "\xFF\xD9", $start);

        return substr($jpeg, $start, $end - $start);
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    private function tempFile(string $bytes, string $extension): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('fw-scrub-').'.'.$extension;
        file_put_contents($path, $bytes);

        return $path;
    }
}
