<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InteriorRoomPreparation;
use App\Services\Interior\RoomPhoto;
use App\Services\Interior\RoomPreparations;
use App\Services\Interior\VisualizationProvider;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class InteriorPreparationController extends Controller
{
    public function __construct(private readonly RoomPreparations $preparations, private readonly VisualizationProvider $provider) {}

    public function availability(Request $request)
    {
        return response()->json(['preparation_enabled' => config('interior_visualization.enabled') === true,
            'generation' => $this->provider->availability(), 'csrf_token' => $request->session()->token(), 'consent_version' => $this->provider->consentVersion(),
            'consent_description' => $this->provider->consentDescription()]);
    }

    public function index(Request $request)
    {
        $data = $request->validate(['product_id' => ['required', 'integer', 'min:1']]);
        $rows = $this->preparations->ownedForProduct((int) $request->user()->id, (int) $data['product_id']);

        return response()->json(['data' => $rows->map(fn (InteriorRoomPreparation $row): array => $this->projection($row))->all()]);
    }

    public function store(Request $request, RoomPhoto $normalizer)
    {
        abort_unless(config('interior_visualization.enabled') === true, 404);
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[A-Za-z0-9._-]{16,128}$/D', $key), 422, 'Передайте уникальный Idempotency-Key.');
        $data = $request->validate([
            'photo' => ['required', 'file', 'max:8192'], 'product_id' => ['required', 'integer', 'min:1'], 'media_id' => ['required', 'integer', 'min:1'],
            'reference_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/D'], 'consent' => ['required', 'accepted'],
            'consent_version' => ['required', Rule::in([$this->provider->consentVersion()])],
        ]);
        $photo = $normalizer->normalize($data['photo']);
        unset($data['photo']);
        $data['product_id'] = (int) $data['product_id'];
        $data['media_id'] = (int) $data['media_id'];
        $row = $this->preparations->create((int) $request->user()->id, $key, $data, $photo);

        return response()->json($this->projection($row), 202);
    }

    public function show(Request $request, string $id)
    {
        return response()->json($this->projection($this->preparations->owned((int) $request->user()->id, $id)));
    }

    public function photo(Request $request, string $id)
    {
        return response($this->preparations->preview((int) $request->user()->id, $id), 200, ['Content-Type' => 'image/jpeg', 'Content-Disposition' => 'inline']);
    }

    public function result(Request $request, string $id)
    {
        return response($this->preparations->result((int) $request->user()->id, $id), 200, ['Content-Type' => 'image/jpeg', 'Content-Disposition' => 'inline']);
    }

    public function cancel(Request $request, string $id)
    {
        return $this->preparations->cancel((int) $request->user()->id, $id) ? response()->noContent() : response()->json(['status' => 'cancelled', 'cleanup_pending' => true], 202);
    }

    private function projection(InteriorRoomPreparation $row): array
    {
        return ['id' => $row->id, 'status' => $row->status, 'product_id' => (int) $row->product_id, 'media_id' => (int) $row->media_id, 'reference_sha256' => $row->reference_sha256,
            'room' => ['width' => (int) $row->room_width, 'height' => (int) $row->room_height, 'bytes' => (int) $row->room_bytes],
            'expires_at' => $row->expires_at->toIso8601String(), 'failure_code' => $row->failure_code,
            'generation' => $this->provider->availability(), 'generation_status' => $row->status === 'cancelled' ? null : $row->generation_status, 'generated' => $row->status === 'prepared' && $row->generation_status === 'completed', 'cleanup_pending' => (bool) $row->cleanup_pending];
    }
}
