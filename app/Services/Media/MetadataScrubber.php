<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Takes location, camera and editing details out of an uploaded photo or
 * video before anyone can download it. On an anonymous wall a photo's GPS
 * position is the poster's home or dorm, so nothing leaves the server with it.
 *
 * Photos are cleaned without re-encoding, so they look exactly as uploaded:
 *
 *  - JPEG: drops the EXIF, XMP, IPTC and comment segments and anything after
 *    the image (Samsung and Google motion photos hide a video there), then
 *    writes back a tiny EXIF holding only the orientation, so a portrait photo
 *    doesn't turn sideways.
 *  - PNG: drops the eXIf, text and timestamp chunks.
 *  - WebP: drops the EXIF and XMP chunks.
 *
 * A photo the parser can't follow is re-encoded with GD instead, which keeps
 * nothing but the pixels. Videos are remuxed by ffmpeg (streams copied, not
 * re-encoded) without their metadata, which is where phones record location.
 * If neither works the file is left as it was and a warning is logged.
 */
class MetadataScrubber
{
    /** Only the orientation (0x0112) survives a JPEG's EXIF. */
    private const ORIENTATION_TAG = 0x0112;

    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const PNG_DROPPED_CHUNKS = ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'];

    private const VIDEO_MUXERS = ['mp4' => 'mp4', 'mov' => 'mov', 'webm' => 'webm'];

    private ?string $ffmpeg = null;

    private bool $ffmpegLooked = false;

    /** Cleans the file at [path] in place. Never throws: a file that can't be cleaned is logged and kept. */
    public function scrub(string $path): void
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            return;
        }

        $kind = self::sniff($bytes);
        if ($kind === 'video') {
            $this->scrubVideo($path);

            return;
        }
        if ($kind === null) {
            return;
        }

        $clean = match ($kind) {
            'jpeg' => self::cleanJpeg($bytes),
            'png' => self::cleanPng($bytes),
            'webp' => self::cleanWebp($bytes),
        } ?? self::reencode($bytes, $kind);

        if ($clean === null) {
            Log::warning('Could not remove metadata from an upload', ['path' => basename($path), 'kind' => $kind]);

            return;
        }

        if ($clean !== $bytes) {
            file_put_contents($path, $clean, LOCK_EX);
        }
    }

    /** What the bytes are, from their first few, never from the name the client sent. */
    public static function sniff(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($bytes, self::PNG_SIGNATURE) => 'png',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'webp',
            substr($bytes, 4, 4) === 'ftyp', str_starts_with($bytes, "\x1A\x45\xDF\xA3") => 'video',
            default => null,
        };
    }

    // --- JPEG ----------------------------------------------------------------------

    public static function cleanJpeg(string $bytes): ?string
    {
        $length = strlen($bytes);
        $jfif = ''; // stays first, straight after the start-of-image marker
        $out = '';
        $orientation = null;
        $pos = 2;

        while ($pos + 4 <= $length) {
            if ($bytes[$pos] !== "\xFF") {
                return null;
            }
            $marker = ord($bytes[$pos + 1]);

            if ($marker === 0xFF) { // fill byte
                $pos++;

                continue;
            }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) { // markers with no length
                $out .= substr($bytes, $pos, 2);
                $pos += 2;

                continue;
            }
            if ($marker === 0xD9) { // end of image before any scan: nothing to show
                return null;
            }

            if ($marker === 0xDA) {
                // Start of scan: the image data runs to the end-of-image marker.
                // Inside it every 0xFF is stuffed (FF00) or a restart/next-scan
                // marker, so the first FFD9 is the real end; what follows it is
                // a trailer (motion-photo video, maker data) and goes too.
                $end = strpos($bytes, "\xFF\xD9", $pos + 2);
                if ($end === false) {
                    return null;
                }

                return "\xFF\xD8".$jfif.self::orientationSegment($orientation).$out.substr($bytes, $pos, $end + 2 - $pos);
            }

            $segmentLength = unpack('n', substr($bytes, $pos + 2, 2))[1];
            if ($segmentLength < 2 || $pos + 2 + $segmentLength > $length) {
                return null;
            }
            $payload = substr($bytes, $pos + 4, $segmentLength - 2);

            if ($marker === 0xE1 && str_starts_with($payload, "Exif\0\0")) {
                $orientation ??= self::tiffOrientation(substr($payload, 6));
            }

            $keep = match (true) {
                $marker === 0xE0 => str_starts_with($payload, "JFIF\0") || str_starts_with($payload, "JFXX\0"),
                $marker === 0xE2 => str_starts_with($payload, "ICC_PROFILE\0"), // colours, not identity
                $marker === 0xEE => str_starts_with($payload, 'Adobe'),        // needed to read CMYK correctly
                $marker >= 0xE0 && $marker <= 0xEF => false,                  // EXIF, XMP, IPTC, maker notes
                $marker === 0xFE => false,                                    // comments
                default => true,                                              // tables and frame headers
            };
            if ($keep && $marker === 0xE0 && $jfif === '' && $out === '') {
                $jfif = substr($bytes, $pos, 2 + $segmentLength);
            } elseif ($keep) {
                $out .= substr($bytes, $pos, 2 + $segmentLength);
            }
            $pos += 2 + $segmentLength;
        }

        return null;
    }

    /** The orientation tag from an EXIF TIFF block, or null if absent or unreadable. */
    private static function tiffOrientation(string $tiff): ?int
    {
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return null;
        }
        $short = fn (int $at) => strlen($tiff) >= $at + 2 ? unpack($order === 'II' ? 'v' : 'n', substr($tiff, $at, 2))[1] : null;
        $long = fn (int $at) => strlen($tiff) >= $at + 4 ? unpack($order === 'II' ? 'V' : 'N', substr($tiff, $at, 4))[1] : null;

        $ifd = $long(4);
        $count = $ifd === null ? null : $short($ifd);
        if ($count === null) {
            return null;
        }

        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($short($entry) === self::ORIENTATION_TAG) {
                $value = $short($entry + 8);

                return $value !== null && $value >= 1 && $value <= 8 ? $value : null;
            }
        }

        return null;
    }

    /** A minimal EXIF segment carrying only [orientation]; nothing at all for the default (1). */
    private static function orientationSegment(?int $orientation): string
    {
        if ($orientation === null || $orientation === 1) {
            return '';
        }

        $tiff = "MM\x00\x2A\x00\x00\x00\x08"          // big-endian header, IFD0 at offset 8
            ."\x00\x01"                                // one entry
            ."\x01\x12\x00\x03\x00\x00\x00\x01"        // Orientation, SHORT, count 1
            .pack('n', $orientation)."\x00\x00"       // the value, padded to 4 bytes
            ."\x00\x00\x00\x00";                       // no next IFD
        $payload = "Exif\0\0".$tiff;

        return "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
    }

    // --- PNG -----------------------------------------------------------------------

    public static function cleanPng(string $bytes): ?string
    {
        $length = strlen($bytes);
        $out = self::PNG_SIGNATURE;
        $pos = 8;

        while ($pos + 12 <= $length) {
            $chunkLength = unpack('N', substr($bytes, $pos, 4))[1];
            $type = substr($bytes, $pos + 4, 4);
            $total = 12 + $chunkLength;
            if ($pos + $total > $length) {
                return null;
            }
            if (! in_array($type, self::PNG_DROPPED_CHUNKS, true)) {
                $out .= substr($bytes, $pos, $total);
            }
            $pos += $total;
            if ($type === 'IEND') {
                return $out; // anything after the end goes too
            }
        }

        return null;
    }

    // --- WebP ----------------------------------------------------------------------

    public static function cleanWebp(string $bytes): ?string
    {
        $riffSize = unpack('V', substr($bytes, 4, 4))[1];
        $end = min(strlen($bytes), 8 + $riffSize);
        $chunks = '';
        $pos = 12;

        while ($pos + 8 <= $end) {
            $fourcc = substr($bytes, $pos, 4);
            $size = unpack('V', substr($bytes, $pos + 4, 4))[1];
            $total = 8 + $size + ($size % 2);
            if ($pos + 8 + $size > $end) {
                return null;
            }
            $chunk = substr($bytes, $pos, min($total, $end - $pos));

            if ($fourcc === 'VP8X') {
                // Clear the "has EXIF" (0x08) and "has XMP" (0x04) flags.
                $chunk[8] = chr(ord($chunk[8]) & ~0x0C);
            }
            if ($fourcc !== 'EXIF' && $fourcc !== 'XMP ') {
                $chunks .= $chunk;
            }
            $pos += $total;
        }

        return $chunks === '' ? null : 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks;
    }

    // --- Fallback and video ---------------------------------------------------------

    /** Pixels only: GD writes none of the original's metadata. Applies a JPEG's orientation first. */
    private static function reencode(string $bytes, string $kind): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }

        if ($kind === 'jpeg') {
            $orientation = self::jpegOrientationFromExif($bytes);
            $image = match ($orientation) {
                3 => imagerotate($image, 180, 0),
                6 => imagerotate($image, -90, 0),
                8 => imagerotate($image, 90, 0),
                default => $image,
            } ?: $image;
        }

        ob_start();
        $written = match ($kind) {
            'jpeg' => imagejpeg($image, null, 90),
            'png' => imagepng($image),
            'webp' => function_exists('imagewebp') && imagewebp($image, null, 90),
        };
        $out = (string) ob_get_clean();
        imagedestroy($image);

        return $written && $out !== '' ? $out : null;
    }

    private static function jpegOrientationFromExif(string $bytes): ?int
    {
        if (! function_exists('exif_read_data')) {
            return null;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));

        return is_array($exif) && isset($exif['Orientation']) ? (int) $exif['Orientation'] : null;
    }

    private function scrubVideo(string $path): void
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $muxer = self::VIDEO_MUXERS[$extension] ?? null;
        $ffmpeg = $this->ffmpeg();
        if ($muxer === null || $ffmpeg === null) {
            Log::warning('Video kept with its metadata: no ffmpeg or unknown container', ['path' => basename($path)]);

            return;
        }

        $temporary = $path.'.clean.'.$extension;
        // Video and audio only, copied as they are: no data tracks, no
        // container or chapter metadata. Rotation lives in the stream's
        // side data, which a stream copy keeps.
        $result = Process::timeout(180)->run([
            $ffmpeg, '-v', 'error', '-y', '-i', $path,
            '-map', '0:v', '-map', '0:a?',
            '-map_metadata', '-1', '-map_chapters', '-1',
            '-c', 'copy', '-f', $muxer, $temporary,
        ]);

        if ($result->successful() && is_file($temporary) && filesize($temporary) > 0) {
            rename($temporary, $path);

            return;
        }

        @unlink($temporary);
        Log::warning('ffmpeg could not remove a video\'s metadata', ['path' => basename($path), 'error' => trim($result->errorOutput())]);
    }

    private function ffmpeg(): ?string
    {
        if (! $this->ffmpegLooked) {
            $this->ffmpegLooked = true;
            // PHP-FPM often runs with an empty PATH, so the usual places are named too.
            $this->ffmpeg = (new ExecutableFinder)->find('ffmpeg', null, ['/usr/local/bin', '/usr/bin']);
        }

        return $this->ffmpeg;
    }
}
