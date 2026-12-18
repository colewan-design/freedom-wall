<?php

use App\Http\Controllers\Admin\ChatModerationController;
use App\Http\Controllers\Admin\SubmissionModerationController;
use App\Http\Controllers\Admin\ThreadModerationController;
use App\Http\Controllers\Admin\WallCommentModerationController;
use App\Http\Controllers\Admin\WallPostModerationController;
use App\Http\Controllers\Api\V1\AppReleaseController;
use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\ConfigController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\JobController;
use App\Http\Controllers\Api\V1\ModeratorController;
use App\Http\Controllers\Api\V1\SubmissionController;
use App\Http\Controllers\Api\V1\ThreadController;
use App\Http\Controllers\Api\V1\WallCommentController;
use App\Http\Controllers\Api\V1\WallController;
use Illuminate\Support\Facades\Route;

/*
| The Android app's API. The contract is docs/api-v1.md in the app's repo.
|
| /api/v1 only ever grows: installed copies lag the server by weeks, so a
| breaking change becomes /api/v2 instead.
|
| Every write goes through the same services the website uses (Forum,
| ChatRoom, WallWriter), so the app can never be a way around the filter,
| the risk check or the moderation queue.
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('config', ConfigController::class)->name('config');

    // The self-updater's manifest. Open, so even a copy that can't check in
    // can find the build that fixes it.
    Route::get('app/latest', [AppReleaseController::class, 'latest'])->name('app.latest');

    Route::post('devices', [DeviceController::class, 'store'])
        ->middleware('throttle:device-register')
        ->name('devices.store');

    Route::middleware(['device', 'idempotent'])->group(function () {
        Route::get('wall', [WallController::class, 'index'])->name('wall');
        Route::get('wall/summary', [WallController::class, 'summary'])->name('wall.summary');
        Route::get('wall/{submission}', [WallController::class, 'show'])
            ->whereNumber('submission')
            ->name('wall.show');
        Route::post('wall/{submission}/comments', [WallCommentController::class, 'store'])
            ->whereNumber('submission')
            ->middleware('throttle:wall-comment')
            ->name('wall.comments.store');

        Route::post('wall-comments/{comment}/vote', [WallCommentController::class, 'vote'])
            ->whereNumber('comment')
            ->middleware('throttle:wall-comment-vote')
            ->name('wall-comments.vote');
        Route::post('wall-comments/{comment}/report', [WallCommentController::class, 'report'])
            ->whereNumber('comment')
            ->middleware('throttle:wall-comment-report')
            ->name('wall-comments.report');
        Route::post('wall-comments/{comment}/mute-author', [WallCommentController::class, 'muteAuthor'])
            ->whereNumber('comment')
            ->middleware('throttle:mute')
            ->name('wall-comments.mute');

        Route::post('submissions', [SubmissionController::class, 'store'])
            ->middleware('throttle:submission')
            ->name('submissions.store');
        Route::get('submissions/receipts', [SubmissionController::class, 'receipts'])->name('submissions.receipts');
        Route::post('submissions/{submission}/vote', [SubmissionController::class, 'vote'])
            ->whereNumber('submission')
            ->middleware('throttle:submission-vote')
            ->name('submissions.vote');
        Route::post('submissions/{submission}/report', [SubmissionController::class, 'report'])
            ->whereNumber('submission')
            ->middleware('throttle:submission-report')
            ->name('submissions.report');

        Route::get('chat/messages', [ChatController::class, 'index'])->name('chat.messages.index');
        Route::post('chat/messages', [ChatController::class, 'store'])
            ->middleware('throttle:chat-message')
            ->name('chat.messages.store');
        Route::put('chat/nickname', [ChatController::class, 'nickname'])
            ->middleware('throttle:chat-nickname')
            ->name('chat.nickname');
        Route::post('chat/messages/{message}/report', [ChatController::class, 'report'])
            ->whereNumber('message')
            ->middleware('throttle:chat-report')
            ->name('chat.messages.report');
        Route::post('chat/messages/{message}/mute-author', [ChatController::class, 'muteAuthor'])
            ->whereNumber('message')
            ->middleware('throttle:mute')
            ->name('chat.messages.mute');

        Route::get('threads', [ThreadController::class, 'index'])->name('threads.index');
        Route::post('threads', [ThreadController::class, 'store'])
            ->middleware('throttle:thread')
            ->name('threads.store');
        Route::get('threads/{thread}', [ThreadController::class, 'show'])
            ->whereNumber('thread')
            ->name('threads.show');
        Route::post('threads/{thread}/replies', [ThreadController::class, 'reply'])
            ->whereNumber('thread')
            ->middleware('throttle:thread-reply')
            ->name('threads.replies.store');
        Route::post('thread-replies/{reply}/vote', [ThreadController::class, 'vote'])
            ->whereNumber('reply')
            ->middleware('throttle:thread-vote')
            ->name('thread-replies.vote');
        Route::post('threads/{thread}/report', [ThreadController::class, 'reportThread'])
            ->whereNumber('thread')
            ->middleware('throttle:thread-report')
            ->name('threads.report');
        Route::post('thread-replies/{reply}/report', [ThreadController::class, 'reportReply'])
            ->whereNumber('reply')
            ->middleware('throttle:thread-report')
            ->name('thread-replies.report');
        Route::post('thread-replies/{reply}/mute-author', [ThreadController::class, 'muteReplyAuthor'])
            ->whereNumber('reply')
            ->middleware('throttle:mute')
            ->name('thread-replies.mute');

        // Moderator mode: a phone paired with a code from the dashboard.
        Route::get('moderator', [ModeratorController::class, 'me'])->name('moderator.me');
        Route::post('moderator/pair', [ModeratorController::class, 'pair'])
            ->middleware('throttle:moderator-pair')
            ->name('moderator.pair');
        Route::middleware('moderator')->prefix('moderator')->name('moderator.')->group(function () {
            Route::post('unpair', [ModeratorController::class, 'unpair'])->name('unpair');
            Route::put('push-token', [ModeratorController::class, 'pushToken'])->name('push-token');
            Route::get('queue', [ModeratorController::class, 'queue'])->name('queue');

            // The dashboard's own moderation actions, so the rules can't drift
            // between the web and the app; api-data wraps them in `data`.
            Route::middleware('api-data')->group(function () {
                Route::post('submissions/{submission}/approve', [SubmissionModerationController::class, 'approve'])->whereNumber('submission')->name('submissions.approve');
                Route::post('submissions/{submission}/reject', [SubmissionModerationController::class, 'reject'])->whereNumber('submission')->name('submissions.reject');

                Route::get('reports/posts', [WallPostModerationController::class, 'reports'])->name('reports.posts');
                Route::post('posts/{submission}/take-down', [WallPostModerationController::class, 'takeDown'])->whereNumber('submission')->name('posts.take-down');
                Route::post('posts/{submission}/keep', [WallPostModerationController::class, 'keep'])->whereNumber('submission')->name('posts.keep');

                Route::get('reports/comments', [WallCommentModerationController::class, 'reports'])->name('reports.comments');
                Route::post('comments/{comment}/hide', [WallCommentModerationController::class, 'hide'])->whereNumber('comment')->name('comments.hide');
                Route::post('comments/{comment}/restore', [WallCommentModerationController::class, 'restore'])->whereNumber('comment')->name('comments.restore');

                Route::get('reports/threads', [ThreadModerationController::class, 'reports'])->name('reports.threads');
                Route::post('threads/{thread}/hide', [ThreadModerationController::class, 'hideThread'])->whereNumber('thread')->name('threads.hide');
                Route::post('thread-replies/{reply}/hide', [ThreadModerationController::class, 'hideReply'])->whereNumber('reply')->name('thread-replies.hide');
                Route::post('thread-reports/{report}/resolve', [ThreadModerationController::class, 'resolve'])->whereNumber('report')->name('thread-reports.resolve');

                Route::get('reports/chat', [ChatModerationController::class, 'reports'])->name('reports.chat');
                Route::post('chat-messages/{message}/hide', [ChatModerationController::class, 'hide'])->whereNumber('message')->name('chat-messages.hide');
                Route::post('chat-messages/{message}/restore', [ChatModerationController::class, 'restore'])->whereNumber('message')->name('chat-messages.restore');
            });
        });

        Route::get('jobs', [JobController::class, 'index'])->name('jobs.index');
        Route::get('jobs/{listing}', [JobController::class, 'show'])
            ->whereNumber('listing')
            ->name('jobs.show');
    });
});
