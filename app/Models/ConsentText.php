<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Versioned consent wording. Rows are never edited: a wording change is a new
 * row with a new version, so old consent records keep the text they were shown.
 */
class ConsentText extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['version', 'body', 'effective_from'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['effective_from' => 'datetime'];
    }

    /**
     * The wording in force right now, or null if none is effective yet.
     */
    public static function current(): ?self
    {
        return static::query()
            ->where('version', 'not like', 'paper-%')
            ->where('version', 'not like', 'marketing-%')
            ->where('effective_from', '<=', now())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The optional "keep me posted" wording (versions starting "marketing-"), shown as its
     * own unticked box. Null means no such wording is published and the form omits the box.
     */
    public static function marketing(): ?self
    {
        return static::query()
            ->where('version', 'like', 'marketing-%')
            ->where('effective_from', '<=', now())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The wording printed on the paper sign-in sheet (versions starting "paper-").
     * Kept apart from current() so a paper wording can never show on the online form.
     */
    public static function paper(): ?self
    {
        return static::query()
            ->where('version', 'like', 'paper-%')
            ->where('effective_from', '<=', now())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The wording with the agent placeholders turned into blanks to write in, for
     * the public printable sheet where no agent is signed in.
     */
    public function renderBlank(): string
    {
        return str_replace(
            ['{agent_name}', '{brokerage}', '{agent_address}', '{agent_phone}'],
            '____________________',
            $this->body,
        );
    }

    /**
     * Fill the agent placeholders for display. The stored body keeps the
     * placeholders; the version identifies exactly what was shown. A detail the
     * agent has not entered drops out together with its comma or brackets.
     */
    public function renderFor(Agent $agent): string
    {
        $values = [
            'agent_name' => (string) $agent->full_name,
            'brokerage' => (string) $agent->brokerage_name,
            'agent_address' => (string) $agent->brokerage_address,
            'agent_phone' => (string) $agent->phone,
        ];

        $body = $this->body;

        foreach ($values as $key => $value) {
            if (blank($value)) {
                $body = str_replace([' ({'.$key.'})', ', {'.$key.'}'], '', $body);
            }
        }

        return str_replace(
            array_map(fn ($k) => '{'.$k.'}', array_keys($values)),
            array_values($values),
            $body,
        );
    }
}
