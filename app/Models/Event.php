<?php

namespace App\Models;

use App\Models\Concerns\SetsCreatedAt;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Event extends Model
{
    use HasFactory, SetsCreatedAt, SoftDeletes;

    public $timestamps = false;

    protected $fillable = [
        'agent_id',
        'slug',
        'address_street',
        'city',
        'province',
        'postal_code',
        'price',
        'bedrooms',
        'bathrooms',
        'blurb',
        'primary_image_url',
        'listing_url',
        'seller_id',
        'event_start',
        'event_end',
        'status',
        'post_event_redirect',
        'custom_redirect_url',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'bathrooms' => 'decimal:1',
            'event_start' => 'datetime',
            'event_end' => 'datetime',
            'recap_sent_at' => 'datetime',
            'created_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function visitors(): HasMany
    {
        return $this->hasMany(Visitor::class);
    }

    /** The owning agent was suspended by the admin: the event goes dark. */
    public function isSuspended(): bool
    {
        return (bool) $this->agent?->isSuspended();
    }

    /**
     * The agent behind this event cannot operate: removed, suspended, or approval revoked.
     * The QR, the short links, the privacy link and every text go quiet. Their data stays.
     */
    public function isDark(): bool
    {
        return ! $this->agent?->canCreateEvents();
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    /**
     * Uses the clock, not the `status` column, so the check-in page is correct
     * even if the status-transition job has not run yet.
     */
    public function hasEnded(): bool
    {
        return now()->greaterThanOrEqualTo($this->event_end);
    }

    /** Minutes either side of the listed times during which the QR still checks guests in. */
    public const CHECKIN_GRACE_MINUTES = 30;

    /** Early arrivals and guests lingering past the end are both real: the QR works in this window. */
    public function checkinOpensAt(): \Illuminate\Support\Carbon
    {
        return $this->event_start->copy()->subMinutes(self::CHECKIN_GRACE_MINUTES);
    }

    public function checkinClosesAt(): \Illuminate\Support\Carbon
    {
        return $this->event_end->copy()->addMinutes(self::CHECKIN_GRACE_MINUTES);
    }

    public function checkinNotOpenYet(): bool
    {
        return now()->lessThan($this->checkinOpensAt());
    }

    public function checkinClosed(): bool
    {
        return now()->greaterThanOrEqualTo($this->checkinClosesAt());
    }

    /**
     * upcoming | live | ended | cancelled, from the clock (not the status column).
     */
    public function phase(): string
    {
        if ($this->isCancelled()) {
            return 'cancelled';
        }

        if (now()->lessThan($this->event_start)) {
            return 'upcoming';
        }

        return $this->hasEnded() ? 'ended' : 'live';
    }

    /**
     * Event times are stored in the app timezone (UTC on the server) but people
     * read them as local clock time. v1 is Ontario-only, so display in Toronto
     * time regardless of the app or server timezone.
     */
    public const DISPLAY_TIMEZONE = 'America/Toronto';

    public function displayStart(): \Illuminate\Support\Carbon
    {
        return $this->event_start->copy()->setTimezone(self::DISPLAY_TIMEZONE);
    }

    public function displayEnd(): \Illuminate\Support\Carbon
    {
        return $this->event_end->copy()->setTimezone(self::DISPLAY_TIMEZONE);
    }

    /**
     * "74 Pinehurst Drive, Welland"
     */
    public function shortAddress(): string
    {
        return $this->address_street.', '.$this->city;
    }
}
