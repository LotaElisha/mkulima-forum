<?php

namespace App\Services\Spine;

use App\Models\DeliveryReceipt;
use App\Models\MessageSuppressionList;
use App\Models\OutboundMessage;
use App\Services\SmsService;
use Illuminate\Support\Facades\Log;

class ChannelBus
{
    protected SmsService $smsService;

    public function __construct(SmsService $smsService)
    {
        $this->smsService = $smsService;
    }

    /**
     * Send one message over one or more channels.
     *
     * Only SMS has a transport today. Every other driver is recorded as
     * not_configured: this used to file a "delivered" receipt for push,
     * WhatsApp, Telegram and email while sending nothing.
     */
    public function send(OutboundMessage $message, array $audience = [], array $channelDrivers = ['push', 'sms']): OutboundMessage
    {
        $message->audience_filter = $audience;
        $message->status = 'processing';
        $message->save();

        $delivered = 0;
        $problems = [];

        foreach ($channelDrivers as $driver) {
            try {
                $outcome = $this->dispatchToDriver($message, $driver, $audience);
            } catch (\Throwable $e) {
                Log::error("ChannelBus dispatch error [{$driver}]", ['exception' => $e]);
                $outcome = 'failed';
            }

            if ($outcome === 'sent') {
                $delivered++;
            } else {
                $problems[] = "{$driver}: {$outcome}";
            }
        }

        $message->status = $delivered > 0 ? 'sent' : 'failed';
        $message->sent_at = $delivered > 0 ? now() : null;
        $message->recipient_count = $delivered;
        $message->error_message = $problems === [] ? null : implode('; ', $problems);
        $message->save();

        return $message;
    }

    /** @return string sent | failed | suppressed | no_recipient | not_configured */
    protected function dispatchToDriver(OutboundMessage $message, string $driver, array $audience): string
    {
        $payload = $message->payload;
        $phone = $audience['phone'] ?? null;

        if ($driver !== 'sms') {
            $this->recordReceipt($message, $audience, $driver, 'not_configured');

            return 'not_configured';
        }

        if (! $phone) {
            return 'no_recipient';
        }

        if ($this->isSuppressed($phone, 'sms')) {
            return 'suppressed';
        }

        if (! $this->smsService->isConfigured()) {
            $this->recordReceipt($message, $audience, 'sms', 'not_configured');

            return 'not_configured';
        }

        $title = $payload['title'] ?? 'Mkulima Forum';
        $result = $this->smsService->send($phone, "{$title}: ".($payload['body'] ?? ''), 'alert');
        $status = ($result['success'] ?? false) ? 'sent' : 'failed';
        $this->recordReceipt($message, $audience, 'sms', $status);

        return $status;
    }

    protected function isSuppressed(string $identifier, string $driver): bool
    {
        return MessageSuppressionList::where('recipient_identifier', $identifier)
            ->where('channel_driver', $driver)
            ->exists();
    }

    protected function recordReceipt(OutboundMessage $message, array $audience, string $driver, string $status): void
    {
        DeliveryReceipt::create([
            'message_id' => $message->id,
            // Told apart by key. is_numeric() filed phone numbers as user ids.
            'recipient_identifier' => $audience['phone'] ?? null,
            'user_id' => $audience['user_id'] ?? null,
            'channel_driver' => $driver,
            'status' => $status,
            // Accepted by the gateway is not delivered to the handset.
            'delivered_at' => null,
        ]);
    }
}
