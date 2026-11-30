<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Message;
use App\Models\SmsSuppression;
use App\Sms\SmsProvider;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one queued message through the SmsProvider.
 *
 * Safe to call twice for the same message (after-response dispatch and the
 * scheduler sweep can race): the first caller claims the row by setting
 * updated_at atomically, everyone else returns without sending.
 *
 * Never throws: a provider failure is recorded on the row (status 'failed'
 * plus the error text), because a failed text must not break the visitor's
 * thank-you page.
 */
class MessageSender
{
    public function __construct(private readonly SmsProvider $provider) {}

    public function send(int $messageId): void
    {
        $claimed = Message::query()
            ->whereKey($messageId)
            ->where('status', 'queued')
            ->whereNull('updated_at')
            ->update(['updated_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $message = Message::query()->with('visitor')->findOrFail($messageId);

        // Opt-out follows the phone number, not the check-in: someone who replied
        // STOP at one open house stays unsubscribed at the next one.
        if ($message->visitor?->sms_opt_out
            || ($message->direction === 'out' && SmsSuppression::blocks($message->to_addr))) {
            $this->finish($message, 'failed', error: 'Suppressed: visitor opted out.');

            return;
        }

        $event = $message->event_id === null ? null : Event::query()->with('agent')->find($message->event_id);

        if ($event !== null && $event->isDark()) {
            $this->finish($message, 'failed', error: $event->agent?->isSuspended() ? 'Suppressed: account suspended.' : 'Suppressed: account not active.');

            return;
        }

        try {
            $result = $this->provider->send($message->to_addr, $message->body);

            $this->finish(
                $message,
                $result->status,
                $result->providerMessageId,
                $result->costCents,
            );
        } catch (Throwable $e) {
            report($e);

            $this->finish($message, 'failed', error: Str::limit($e->getMessage(), 500, ''));
        }
    }

    private function finish(Message $message, string $status, ?string $providerId = null, ?int $costCents = null, ?string $error = null): void
    {
        $message->forceFill([
            'status' => $status,
            'provider_message_id' => $providerId,
            'cost_cents' => $costCents,
            'error' => $error,
            'updated_at' => now(),
        ])->save();
    }
}
