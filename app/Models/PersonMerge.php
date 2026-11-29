<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property Person $canonical
 * @property Account $merger
 */
final class PersonMerge extends Model
{
    use HasPublicUlid;

    protected $fillable = ['ulid', 'canonical_person_id', 'duplicate_document', 'duplicate_name', 'merged_by'];

    /** @return BelongsTo<Person, $this> */
    public function canonical(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'canonical_person_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function merger(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'merged_by');
    }
}
