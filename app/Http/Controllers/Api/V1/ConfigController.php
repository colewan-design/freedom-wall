<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Submission;
use App\Models\SubmissionComment;
use App\Models\SubmissionCommentReport;
use App\Rules\MediaAttachment;
use Illuminate\Http\JsonResponse;

/**
 * Everything the app would otherwise hard-code: the hashtags, the rules, the
 * report reasons, upload limits and helplines, plus the oldest build the
 * server still supports. The app asks once at launch and keeps the answer.
 */
class ConfigController extends ApiController
{
    public function __invoke(): JsonResponse
    {
        return $this->data([
            'categories' => Submission::CATEGORIES,
            'rules' => config('mobile.rules', []),
            'report_reasons' => SubmissionCommentReport::REASONS,
            'max_comment_length' => SubmissionComment::MAX_BODY_LENGTH,
            'media' => [
                'max_attachments' => MediaAttachment::MAX_ATTACHMENTS,
                'max_videos' => MediaAttachment::MAX_VIDEOS,
                'max_video_seconds' => MediaAttachment::MAX_VIDEO_SECONDS,
                'max_image_kilobytes' => MediaAttachment::MAX_IMAGE_KILOBYTES,
                'max_video_kilobytes' => MediaAttachment::MAX_VIDEO_KILOBYTES,
            ],
            'support' => config('moderation.support'),
            'min_version_code' => (int) config('mobile.min_version_code', 1),
            'notice' => config('mobile.notice') ?: null,
        ]);
    }
}
