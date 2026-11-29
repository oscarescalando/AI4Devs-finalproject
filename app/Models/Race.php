<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class Race extends Model
{
    use HasPublicUlid;

    protected $fillable = ['ulid', 'event_id', 'name'];

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** Bloque de dorsales de la carrera (RF-29, TQ-055): uno por carrera. */
    /** @return HasOne<BibRange, $this> */
    public function bibRange(): HasOne
    {
        return $this->hasOne(BibRange::class);
    }

    /** @return HasMany<Wave, $this> */
    public function waves(): HasMany
    {
        return $this->hasMany(Wave::class);
    }

    /** @return HasMany<Entry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }
}
