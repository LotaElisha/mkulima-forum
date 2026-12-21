<?php

namespace App\Services\Verify;

use App\Models\ProductBatch;
use App\Models\ProductSerial;
use App\Models\RecallNotice;
use App\Models\RegulatedProduct;
use App\Models\VerificationResult;
use App\Models\VerificationScan;

class VerificationEngine
{
    protected RiskEngine $riskEngine;

    public function __construct(RiskEngine $riskEngine)
    {
        $this->riskEngine = $riskEngine;
    }

    /**
     * Resolve scan input to a single comprehensive VerificationResult.
     */
    public function verify(string $rawInput, string $scanMethod = 'barcode', ?int $userId = null, ?int $geoUnitId = null, bool $isOffline = false): array
    {
        $scan = VerificationScan::create([
            'scanner_id' => $userId,
            'scan_method' => $scanMethod,
            'raw_input' => trim($rawInput),
            'geo_unit_id' => $geoUnitId,
            'is_offline' => $isOffline,
            'occurred_at' => now(),
        ]);

        $input = trim($rawInput);

        // 1. Check Product Serials first (Track & Trace)
        $serial = ProductSerial::with(['product', 'batch'])->where('internal_serial', $input)
            ->orWhere('manufacturer_serial', $input)->first();

        $product = $serial ? $serial->product : null;
        $batch = $serial ? $serial->batch : null;

        // 2. Registration number, then the whole trade name. Whole, because a
        // partial match used to answer: scanning "1", "a" or "%" found some
        // registered product and told the farmer the bag was safe.
        if (! $product) {
            $product = RegulatedProduct::whereRaw('lower(registration_number) = lower(?)', [$input])->first()
                ?? RegulatedProduct::whereRaw('lower(trade_name) = lower(?)', [$input])->first();
        }

        // 3. Batch number on its own, when it points at one product only.
        if (! $product) {
            $batches = ProductBatch::with('product')
                ->whereRaw('lower(batch_number) = lower(?)', [$input])->limit(2)->get();

            if ($batches->count() === 1) {
                $batch = $batches->first();
                $product = $batch->product;
            }
        }

        if ($product) {
            $scan->product_id = $product->id;
            $scan->save();
        }

        // 4. Calculate Risk Score & Signals via RiskEngine
        $riskData = $this->riskEngine->assessRisk($product, $batch, $serial, $input, $geoUnitId);
        $score = $riskData['score'];
        $reasons = $riskData['reasons'];

        // 5. Determine Result Status based on rules
        $status = 'UNVERIFIED';
        $provenance = $product ? $product->provenance : 'PLATFORM';
        $confidence = $product ? $product->confidence : 50;

        if (! $product) {
            $status = 'UNVERIFIED';
            $reasons[] = 'Sio katika daftari ya sasa ya pembejeo / Product not found in current registry';
        } else {
            // Check recall/suspension status
            $activeRecall = RecallNotice::where('product_id', $product->id)->where('status', 'ACTIVE')->first();
            if ($activeRecall) {
                $status = 'RECALLED';
                $reasons[] = "BIDHAA IMERUDISHWA SOKONI: {$activeRecall->reason} / PRODUCT RECALLED";
            } elseif ($product->registration_status !== 'REGISTERED') {
                // Anything but REGISTERED, so a status nobody thought of here
                // fails safe. SUSPENDED and EXPIRED used to read as registered.
                $status = 'SUSPENDED';
                $reasons[] = "USAJILI HAUTUMIKI ({$product->registration_status}) / Registration is not in force";
            } elseif ($product->expiry_date && $product->expiry_date->endOfDay()->isPast()) {
                $status = 'SUSPENDED';
                $reasons[] = 'MUDA WA USAJILI UMEISHA / Registration has expired';
            } elseif ($batch?->expiry_date && $batch->expiry_date->endOfDay()->isPast()) {
                $status = 'SUSPENDED';
                $reasons[] = 'MUDA WA MATUMIZI WA KUNDI HILI UMEISHA / This batch is past its expiry date';
            } elseif ($score >= 70) {
                $status = 'SUSPICIOUS';
                $reasons[] = "INATILIWA SHAKA: Alama za hatari ni {$score}/100 / High risk warning";
            } elseif ($product->provenance === 'REGULATORY') {
                $status = 'REGISTERED_SOURCE_CONFIRMED';
                $reasons[] = "Imesajiliwa — taarifa kutoka chanzo cha kisheria ({$product->authority?->acronym}) / Registered regulatory record matched";
            } elseif ($product->provenance === 'PLATFORM') {
                $status = 'VERIFIED';
                $reasons[] = 'Imethibitishwa na Mkulima Forum / Mkulima Verified';
            } else {
                $status = 'COMMUNITY_SUPPLIER_RECORD';
                $reasons[] = 'Taarifa ya msambazaji kutoka kwenye jamii / Community supplier record matched';
            }
        }

        $recommendedAction = [
            'sw' => $this->getRecommendedActionSw($status, $score),
            'en' => $this->getRecommendedActionEn($status, $score),
        ];

        $result = VerificationResult::create([
            'scan_id' => $scan->id,
            'status' => $status,
            'provenance' => $provenance,
            'confidence' => $confidence,
            'reasons' => $reasons,
            'recommended_action' => $recommendedAction,
            'risk_score' => $score,
            'as_of' => $product ? ($product->as_of ?? now()) : now(),
        ]);

        return [
            'scan_uuid' => $scan->uuid,
            'status' => $result->status,
            'provenance' => $result->provenance,
            'confidence' => $result->confidence,
            'risk_score' => $result->risk_score,
            'as_of' => $result->as_of->toIso8601String(),
            'reasons' => $result->reasons,
            'recommended_action' => $result->recommended_action,
            'product' => $product ? [
                'uuid' => $product->uuid,
                'trade_name' => $product->trade_name,
                'registration_number' => $product->registration_number,
                'active_ingredient' => $product->active_ingredient,
                'authority' => $product->authority?->acronym,
                'status' => $product->registration_status,
            ] : null,
            'batch' => $batch ? [
                'batch_number' => $batch->batch_number,
                'expiry_date' => $batch->expiry_date ? $batch->expiry_date->toDateString() : null,
            ] : null,
        ];
    }

    protected function getRecommendedActionSw(string $status, int $score): string
    {
        return match ($status) {
            // A record match is about the product, not about the bag in hand.
            'VERIFIED', 'REGISTERED_SOURCE_CONFIRMED' => 'Taarifa zinalingana na daftari. Hii haithibitishi kuwa kifungashio hiki ni halisi: kagua muhuri, lebo na tarehe ya mwisho kabla ya kutumia.',
            'RECALLED', 'SUSPENDED' => 'USITUMIE PEMBEJEO HII. Imeondolewa sokoni, imesimamishwa au muda wake umeisha. Tuma ripoti kupitia Mkulima Forum.',
            'SUSPICIOUS' => 'TILIWA SHAKA! Usinunue wala kutumia kabla ya kuhakikisha duka na namba ya usajili. Ripoti iwapo umeinunua tayari.',
            'COMMUNITY_SUPPLIER_RECORD' => 'Taarifa ipo lakini haijathibitishwa rasmi. Nunua kutoka kwa mawakala waliothibitishwa.',
            default => 'Pembejeo hii haipo kwenye daftari ya sasa. Hakikisha chapa na namba ya usajili kwenye kifungashio.',
        };
    }

    protected function getRecommendedActionEn(string $status, int $score): string
    {
        return match ($status) {
            'VERIFIED', 'REGISTERED_SOURCE_CONFIRMED' => 'The details match the register. That does not prove this pack is genuine: check the seal, label and expiry date before use.',
            'RECALLED', 'SUSPENDED' => 'DO NOT USE THIS PRODUCT. It is recalled, suspended or out of date. Report via Mkulima Forum.',
            'SUSPICIOUS' => 'WARNING: SUSPICIOUS PRODUCT. Verify dealer licence and serial before use. Submit report if purchased.',
            'COMMUNITY_SUPPLIER_RECORD' => 'Supplier record exists but not independently confirmed against regulatory registry.',
            default => 'Product not found in current registry database. Check label registration details.',
        };
    }
}
