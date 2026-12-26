<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Database\Eloquent\Model;

/** What a person wrote, or an answer. `state`: writing, done, stopped, failed. */
final class Message extends Model
{
    protected $table = 'helpx_messages';

    protected $guarded = [];

    protected $casts = ['text' => 'encrypted', 'steps' => 'encrypted:array', 'sent' => 'encrypted:array'];

    /** An answer whose process is gone would be "writing" for ever. A living one touches its row every few seconds. */
    public function lost(): bool
    {
        return $this->state === 'writing' && $this->updated_at < now()->subSeconds(45);
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        $lost = $this->lost();

        return ['id' => $this->id, 'who' => $this->who, 'text' => $this->text, 'sent' => (bool) ($this->getAttributes()['has_sent'] ?? isset($this->getAttributes()['sent'])), 'steps' => $this->steps ?? [], 'state' => $lost ? 'failed' : $this->state,
            'reason' => $lost ? 'broken' : $this->problem, 'problem' => $lost ? Rules::say('broken') : ($this->problem === null ? null : Rules::say($this->problem)), 'at' => $this->created_at?->toIso8601ZuluString()];
    }
}
