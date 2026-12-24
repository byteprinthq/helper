<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One conversation of one person about one server. */
final class Talk extends Model
{
    protected $table = 'helpx_talks';

    protected $guarded = [];

    protected $casts = ['title' => 'encrypted'];

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('id');
    }

    /** @return HasMany<Proposal, $this> */
    public function proposals(): HasMany
    {
        return $this->hasMany(Proposal::class)->orderBy('id');
    }
}
