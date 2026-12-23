<?php

namespace App\Services\Payments;

use App\Models\Escrow;
use App\Models\EscrowLedger;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EscrowService
{
    protected MpesaService $mpesa;

    protected TigoPesaService $tigoPesa;

    public function __construct()
    {
        $this->mpesa = new MpesaService;
        $this->tigoPesa = new TigoPesaService;
    }

    /**
     * Create escrow for an order
     */
    public function createEscrow(Order $order, string $paymentMethod): Escrow
    {
        return DB::transaction(function () use ($order, $paymentMethod) {
            $escrow = Escrow::create([
                // Explicit: webhooks/jobs have no authenticated user for the
                // BelongsToTenant trait to infer from.
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                'buyer_id' => $order->buyer_id,
                'seller_id' => $order->seller_id,
                'amount' => $order->total,
                'currency' => $order->currency ?? 'TZS',
                'payment_method' => $paymentMethod,
                'status' => 'pending',
                'hold_until' => now()->addDays(7),
            ]);

            return $escrow;
        });
    }

    /**
     * Initiate payment via selected method
     */
    public function initiatePayment(Escrow $escrow, string $phone): array
    {
        $reference = 'MKF'.$escrow->id.strtoupper(substr(uniqid(), -6));
        $description = 'Payment for order #'.$escrow->order_id;

        return match ($escrow->payment_method) {
            'mpesa' => $this->mpesa->stkPush(
                $phone,
                $escrow->amount,
                $reference,
                $description
            ),
            'tigopesa' => $this->tigoPesa->pushPayment(
                $phone,
                $escrow->amount,
                $reference,
                $description
            ),
            default => [
                'success' => false,
                'message' => 'Unsupported payment method',
            ],
        };
    }

    /**
     * Release funds to seller after delivery confirmation
     */
    public function releaseFunds(Escrow $escrow): array
    {
        return DB::transaction(function () use ($escrow) {
            // Read again under a lock: two confirmations, or a release and a
            // refund, could both pass a check made on a stale copy.
            $escrow = Escrow::withoutGlobalScopes()->lockForUpdate()->findOrFail($escrow->id);

            if ($escrow->status !== 'held') {
                return [
                    'success' => false,
                    'message' => 'Escrow is not in held status',
                ];
            }

            $escrow->update([
                'status' => 'released',
                'released_at' => now(),
            ]);

            EscrowLedger::create([
                'escrow_id' => $escrow->id,
                'entry_type' => 'release',
                'amount' => -$escrow->amount,
                'balance_after' => 0,
                'description' => 'Funds released to seller',
            ]);

            // Update order status
            $escrow->order->update(['status' => 'completed']);

            return [
                'success' => true,
                'message' => 'Funds released successfully',
            ];
        });
    }

    /**
     * Refund buyer (dispute resolution)
     */
    public function refundBuyer(Escrow $escrow, string $reason): array
    {
        return DB::transaction(function () use ($escrow, $reason) {
            $escrow = Escrow::withoutGlobalScopes()->lockForUpdate()->findOrFail($escrow->id);

            // Pending means no money arrived, so there is nothing to give back
            // and no ledger entry to write. Buyers cancel those instead.
            if (! in_array($escrow->status, ['held', 'disputed'], true)) {
                return [
                    'success' => false,
                    'message' => 'Escrow cannot be refunded',
                ];
            }

            $escrow->update([
                'status' => 'refunded',
                'released_at' => now(),
            ]);

            EscrowLedger::create([
                'escrow_id' => $escrow->id,
                'entry_type' => 'refund',
                'amount' => -$escrow->amount,
                'balance_after' => 0,
                'description' => 'Refund to buyer: '.$reason,
            ]);

            $escrow->order->update(['status' => 'refunded']);

            return [
                'success' => true,
                'message' => 'Refund processed successfully',
            ];
        });
    }

    /**
     * What a buyer may do alone: cancel before paying, or open a dispute after.
     *
     * A buyer used to be able to refund a held escrow by themselves, including
     * after the goods had arrived. Staff decide a dispute.
     */
    public function requestRefund(Escrow $escrow, string $reason): array
    {
        return DB::transaction(function () use ($escrow, $reason) {
            $escrow = Escrow::withoutGlobalScopes()->lockForUpdate()->findOrFail($escrow->id);

            $next = match ($escrow->status) {
                'pending' => 'failed',
                'held' => 'disputed',
                default => null,
            };

            if ($next === null) {
                return ['success' => false, 'message' => __('payments.refund_not_possible')];
            }

            $escrow->update(['status' => $next, 'failure_reason' => $reason]);

            if ($next === 'disputed') {
                $escrow->order->update(['status' => 'disputed']);
            }

            return [
                'success' => true,
                'status' => $next,
                'message' => __($next === 'disputed' ? 'payments.dispute_opened' : 'payments.payment_cancelled'),
            ];
        });
    }

    /**
     * Handle M-Pesa callback
     */
    public function handleMpesaCallback(array $data): void
    {
        $callback = $data['Body']['stkCallback'] ?? null;

        if (! $callback) {
            Log::warning('Invalid M-Pesa callback', $data);

            return;
        }

        $checkoutRequestId = $callback['CheckoutRequestID'] ?? null;
        $resultCode = $callback['ResultCode'] ?? null;
        $resultDesc = $callback['ResultDesc'] ?? '';
        $metadata = collect($callback['CallbackMetadata']['Item'] ?? [])
            ->filter(fn ($item) => isset($item['Name']))
            ->mapWithKeys(fn ($item) => [$item['Name'] => $item['Value'] ?? null]);

        // Idempotent processing: lock the row and only act on escrows still
        // awaiting payment. Mobile money gateways retry callbacks — a
        // duplicate must not double-post ledger entries or flip status.
        DB::transaction(function () use ($checkoutRequestId, $resultCode, $resultDesc, $metadata) {
            $escrow = Escrow::where('transaction_reference', $checkoutRequestId)
                ->lockForUpdate()
                ->first();

            if (! $escrow) {
                Log::warning('Escrow not found for checkout request', ['checkout_id' => $checkoutRequestId]);

                return;
            }

            if ($resultCode === 0 && $escrow->status === 'failed') {
                // Money arrived for an attempt we had closed. Someone has to
                // look at it; dropping it silently would lose a farmer's cash.
                Log::critical('Payment received for a closed escrow; reconcile by hand', [
                    'escrow_id' => $escrow->id,
                ]);

                return;
            }

            if (! in_array($escrow->status, ['pending', 'initiated'])) {
                Log::info('Duplicate payment callback ignored', [
                    'escrow_id' => $escrow->id,
                    'status' => $escrow->status,
                ]);

                return;
            }

            if ($resultCode === 0) {
                $paidAmount = $metadata->get('Amount');
                if (! is_numeric($paidAmount) || abs((float) $paidAmount - (float) $escrow->amount) > 0.01) {
                    $escrow->update([
                        'status' => 'failed',
                        'failure_reason' => 'Payment callback amount was missing or did not match the escrow.',
                    ]);
                    Log::warning('M-Pesa callback amount mismatch', [
                        'escrow_id' => $escrow->id,
                        'expected' => (float) $escrow->amount,
                        'received' => $paidAmount,
                    ]);

                    return;
                }

                // Payment successful
                $escrow->update([
                    'status' => 'held',
                    'paid_at' => now(),
                    'provider_reference' => $metadata->get('MpesaReceiptNumber'),
                    'metadata' => array_merge($escrow->metadata ?? [], ['callback' => $metadata->all()]),
                ]);

                EscrowLedger::create([
                    'escrow_id' => $escrow->id,
                    'entry_type' => 'deposit',
                    'amount' => $escrow->amount,
                    'balance_after' => $escrow->amount,
                    'description' => 'M-Pesa payment received: '.$resultDesc,
                ]);

                $escrow->order->update(['status' => 'paid']);
            } else {
                // Payment failed
                $escrow->update([
                    'status' => 'failed',
                    'failure_reason' => $resultDesc,
                ]);

                Log::error('M-Pesa payment failed', [
                    'escrow_id' => $escrow->id,
                    'result' => $resultDesc,
                ]);
            }
        });
    }

    /**
     * Get escrow statistics
     */
    public function getStats(?int $userId = null): array
    {
        $query = Escrow::query();

        if ($userId) {
            $query->where(fn ($q) => $q->where('buyer_id', $userId)->orWhere('seller_id', $userId));
        }

        return [
            'total_escrows' => $query->count(),
            'total_held' => (clone $query)->where('status', 'held')->sum('amount'),
            'total_released' => (clone $query)->where('status', 'released')->sum('amount'),
            'total_refunded' => (clone $query)->where('status', 'refunded')->sum('amount'),
            'pending_count' => (clone $query)->where('status', 'pending')->count(),
            'held_count' => (clone $query)->where('status', 'held')->count(),
        ];
    }
}
