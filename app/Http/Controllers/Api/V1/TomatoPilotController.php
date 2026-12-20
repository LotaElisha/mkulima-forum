<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\UploadRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class TomatoPilotController
{
    public function store(Request $request): JsonResponse
    {
        $this->authorizeParticipant($request, 'farmer');
        $data = $request->validate([
            'submission_id' => ['required', 'uuid'],
            'symptoms' => ['required', 'string', 'max:1000'],
            'photo' => ['required', ...UploadRules::raster(2048), 'dimensions:max_width=2048,max_height=2048'],
            'consent' => ['accepted', 'required'],
        ]);
        $photo = $data['photo'];
        $bytes = $photo->get();
        $hash = hash('sha256', json_encode([$data['symptoms'], hash('sha256', $bytes)], JSON_THROW_ON_ERROR));
        $key = [
            'tenant_id' => $request->user()->tenant_id,
            'farmer_id' => $request->user()->id,
            'submission_id' => strtolower($data['submission_id']),
        ];

        // PostgreSQL's unique constraint is the final authority, even if two retries arrive together.
        $created = $this->scope($request)->insertOrIgnore($key + [
            'id' => (string) Str::uuid(),
            'symptoms' => $data['symptoms'],
            'photo_base64' => base64_encode($bytes),
            'photo_mime' => $photo->getMimeType(),
            'payload_hash' => $hash,
            'received_at' => now(),
        ]);
        $row = $this->scope($request)->where($key)->firstOrFail();
        abort_unless(hash_equals($row->payload_hash, $hash), 409, 'Taarifa za ombi hili zimebadilika.');

        return $this->json($this->present($row), $created ? 201 : 200);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->authorizeParticipant($request, 'farmer');
        $row = $this->scope($request)->where('farmer_id', $request->user()->id)->where('id', $id)->firstOrFail();

        return $this->json($this->present($row));
    }

    public function queue(Request $request): JsonResponse
    {
        $this->authorizeParticipant($request, 'reviewer');
        $rows = $this->scope($request)->whereNull('reviewed_at')->orderBy('received_at')->orderBy('id')
            ->limit(50)->get(['id', 'symptoms', 'received_at', 'reviewed_at', 'reply_sw']);

        return $this->json($rows->map(fn ($row) => $this->present($row) + [
            'symptoms' => $row->symptoms,
            'photo_url' => route('tomato-pilot.photo', ['id' => $row->id], false),
        ])->all());
    }

    public function photo(Request $request, string $id): Response
    {
        $this->authorizeParticipant($request, 'reviewer');
        $row = $this->scope($request)->where('id', $id)->firstOrFail(['photo_base64', 'photo_mime']);

        return response(base64_decode($row->photo_base64, true), 200, [
            'Content-Type' => $row->photo_mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $this->authorizeParticipant($request, 'reviewer');
        $data = $request->validate(['reply_sw' => ['required', 'string', 'max:1500']]);
        $query = $this->scope($request)->where('id', $id);
        $updated = (clone $query)->whereNull('reviewed_at')->update([
            'reviewer_id' => $request->user()->id,
            'reply_sw' => $data['reply_sw'],
            'reviewed_at' => now(),
        ]);
        $row = $query->firstOrFail();
        if (! $updated) {
            abort_unless((string) $row->reviewer_id === (string) $request->user()->id
                && $row->reply_sw === $data['reply_sw'], 409, 'Jibu la ombi hili tayari limewasilishwa.');
        }

        return $this->json($this->present($row));
    }

    private function scope(Request $request): \Illuminate\Database\Query\Builder
    {
        return DB::table('tomato_pilot_cases')->where('tenant_id', $request->user()->tenant_id);
    }

    private function authorizeParticipant(Request $request, string $kind): void
    {
        abort_unless(config('tomato_pilot.enabled'), 404);
        $user = $request->user();
        $ids = array_map(fn ($id) => trim((string) $id), config("tomato_pilot.{$kind}_ids", []));
        abort_unless($user->is_active && $user->tenant_id
            && in_array((string) $user->id, $ids, true)
            && ($kind !== 'reviewer' || $user->is_verified_expert), 403);
    }

    private function present(object $row): array
    {
        return [
            'id' => $row->id,
            'status' => $row->reviewed_at ? 'reviewed' : 'awaiting_review',
            'received_at' => $row->received_at,
            'reviewed_at' => $row->reviewed_at,
            'reply_sw' => $row->reviewed_at ? $row->reply_sw : null,
        ];
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }
}
