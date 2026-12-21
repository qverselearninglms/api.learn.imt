<?php

namespace App\Modules\AI\Services;

use Illuminate\Support\Facades\DB;

/**
 * The last turns of a conversation in the shape the Messages API takes
 * (2026-12-09). Ordered by id: messages saved in the same second kept a
 * random order by created_at. The window must start with a user turn,
 * so a leading assistant reply cut by the limit is dropped.
 */
final class AiHistory
{
    /** @return list<array{role: string, content: mixed}> */
    public static function recent(int $conversationId, ?int $limit = null): array
    {
        $limit ??= AiLimits::historyMessages();
        $rows = DB::table('ai_messages')->where('conversation_id', $conversationId)->whereIn('role', ['user', 'assistant'])
            ->orderByDesc('id')->limit($limit)->get(['role', 'content'])->reverse()->values();
        $messages = $rows->map(fn ($m) => ['role' => $m->role, 'content' => json_decode($m->content, true) ?: [['type' => 'text', 'text' => (string) $m->content]]])->all();
        while ($messages !== [] && $messages[0]['role'] !== 'user') {
            array_shift($messages);
        }

        return $messages;
    }
}
