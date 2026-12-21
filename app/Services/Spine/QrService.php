<?php

namespace App\Services\Spine;

use App\Models\ShortLink;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class QrService
{
    /**
     * Generate short link and QR SVG data for any target URL or entity.
     */
    public function generate(string $targetUrl, string $linkType = 'general', ?Model $subject = null): array
    {
        $slug = Str::random(8);

        $shortLink = ShortLink::create([
            'slug' => $slug,
            'target_url' => $targetUrl,
            'link_type' => $linkType,
            'subject_type' => $subject ? get_class($subject) : null,
            'subject_id' => $subject ? $subject->getKey() : null,
            'is_active' => true,
        ]);

        $shortUrl = url("/c/{$slug}");

        $qrSvg = $this->renderSvg($shortUrl);

        return [
            'slug' => $slug,
            'short_url' => $shortUrl,
            'target_url' => $targetUrl,
            'qr_svg' => $qrSvg,
            'short_link_id' => $shortLink->id,
        ];
    }

    /** A code that scans. This used to be a fixed drawing that only looked like one. */
    private function renderSvg(string $text): string
    {
        return (new QRCode(new QROptions([
            'outputType' => QROutputInterface::MARKUP_SVG,
            'outputBase64' => false,
        ])))->render($text);
    }
}
