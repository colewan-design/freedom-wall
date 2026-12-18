<?php

namespace App\Services\Chat;

use App\Models\AuthorMute;
use App\Models\ChatMessage;
use App\Models\ChatMessageReport;
use App\Services\ContentFilterService;
use App\Services\IpHasher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The global chat room, shared by the website and the app. Both read the same
 * history and presence, and every message goes through the same filter.
 */
class ChatRoom
{
    /** How recently a nickname must have posted to count as still in the room. */
    public const ONLINE_WINDOW_MINUTES = 15;

    public const ACTIVE_MEMBER_LIMIT = 8;

    /** What a fresh visitor scrolls back through. */
    public const HISTORY_LIMIT = 80;

    /** The most one poll returns; the next poll picks up the rest. */
    public const POLL_LIMIT = 50;

    public const POLL_SECONDS = 4;

    /** What a message carries out of the room. author_token is read only to tell a phone which messages are its own; the model hides it from JSON. */
    private const COLUMNS = ['id', 'nickname', 'content', 'sent_at', 'author_token'];

    public function __construct(
        private readonly ContentFilterService $contentFilter,
        private readonly IpHasher $ipHasher,
    ) {}

    /**
     * The newest messages, oldest first. Taken-down messages never come back,
     * and neither do the authors [mutedTokens] lists (the reader's mutes).
     *
     * @param  list<string>  $mutedTokens
     * @return Collection<int, ChatMessage>
     */
    public function latest(int $limit = self::HISTORY_LIMIT, array $mutedTokens = []): Collection
    {
        return $this->readable($mutedTokens)
            ->newestFirst()
            ->limit($limit)
            ->get(self::COLUMNS)
            ->sortBy('id')
            ->values();
    }

    /**
     * @param  list<string>  $mutedTokens
     * @return Collection<int, ChatMessage>
     */
    public function after(int $afterId, int $limit = self::POLL_LIMIT, array $mutedTokens = []): Collection
    {
        return $this->readable($mutedTokens)
            ->where('id', '>', max(0, $afterId))
            ->orderBy('id')
            ->limit($limit)
            ->get(self::COLUMNS);
    }

    /**
     * One open report per reader per message: pressing Report twice is the
     * same person, and duplicates bury the next real one.
     */
    public function report(ChatMessage $message, string $reason, string $reporterToken, ?string $ip): ChatMessageReport
    {
        $existing = ChatMessageReport::query()
            ->open()
            ->where('chat_message_id', $message->id)
            ->where('reporter_token', $reporterToken)
            ->first();

        return $existing ?? ChatMessageReport::query()->create([
            'chat_message_id' => $message->id,
            'reason' => $reason,
            'reporter_token' => $reporterToken,
            'ip_hash' => $this->ipHasher->hash((string) $ip),
        ]);
    }

    /** The reader stops seeing this message's author. Nobody is told. */
    public function muteAuthorOf(ChatMessage $message, string $muterToken): bool
    {
        return AuthorMute::mute($muterToken, $message->author_token);
    }

    /**
     * Visible messages, minus muted authors. A message from before authors
     * were recorded has no token, so no mute can match it: it stays.
     *
     * @param  list<string>  $mutedTokens
     */
    private function readable(array $mutedTokens): Builder
    {
        return ChatMessage::query()
            ->visible()
            ->when($mutedTokens !== [], fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('author_token')->orWhereNotIn('author_token', $mutedTokens),
            ));
    }

    /**
     * Who is still in the room, newest activity first. The room has no
     * connection state, so "online" is inferred from recent message times.
     *
     * @return array{members: list<array{nickname: string, last_sent_at: Carbon}>, online_count: int, window_minutes: int}
     */
    public function presence(): array
    {
        $since = now()->subMinutes(self::ONLINE_WINDOW_MINUTES);

        $members = ChatMessage::query()
            ->where('sent_at', '>=', $since)
            ->groupBy('nickname')
            ->orderByDesc('last_sent_at')
            ->limit(self::ACTIVE_MEMBER_LIMIT)
            ->selectRaw('nickname, MAX(sent_at) as last_sent_at')
            ->get()
            ->map(fn (ChatMessage $row) => [
                'nickname' => $row->nickname,
                'last_sent_at' => Carbon::parse($row->last_sent_at),
            ])
            ->all();

        return [
            'members' => $members,
            'online_count' => ChatMessage::query()
                ->where('sent_at', '>=', $since)
                ->distinct()
                ->count('nickname'),
            'window_minutes' => self::ONLINE_WINDOW_MINUTES,
        ];
    }

    /** @return array{total: int, today: int} */
    public function stats(): array
    {
        return [
            'total' => ChatMessage::query()->count(),
            'today' => ChatMessage::query()->whereDate('sent_at', today())->count(),
        ];
    }

    /** [authorToken] is the sender's visitor token (ForumVisitor): what a mute matches on. */
    public function send(string $nickname, string $content, ?string $ip, ?string $authorToken = null): ChatMessage
    {
        $content = trim($content);

        if ($this->contentFilter->containsBlockedContent($content)) {
            throw ValidationException::withMessages([
                'content' => 'Your message contains content that is not allowed.',
            ]);
        }

        $message = new ChatMessage([
            'nickname' => $nickname,
            'content' => $content,
            'ip_hash' => $this->ipHasher->hash((string) $ip),
            'author_token' => $authorToken,
        ]);

        // The column defaults to the insert time, but the model never reads it
        // back. Set it here so the sender's copy carries its time.
        $message->sent_at = now();
        $message->save();

        return $message;
    }

    public function assertNicknameAllowed(string $nickname): void
    {
        if ($this->contentFilter->containsBlockedContent($nickname)) {
            throw ValidationException::withMessages([
                'nickname' => 'That nickname contains content that is not allowed.',
            ]);
        }
    }
}
