<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property Event $event
 * @property Account $account
 */
final class Export extends Model
{
    use HasPublicUlid;

    protected $fillable = ['ulid', 'event_id', 'account_id', 'kind', 'format', 'columns', 'filters', 'row_count', 'ip'];

    protected function casts(): array
    {
        return [
            'columns' => 'array',
            'filters' => 'array',
            'row_count' => 'integer',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
