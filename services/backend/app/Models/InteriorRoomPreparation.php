<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class InteriorRoomPreparation extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $visible = []; // Never serialize the model directly; the controller projects an explicit allowlist.

    protected $hidden = ['id', 'user_id', 'key_hash', 'fingerprint', 'product_id', 'media_id', 'reference_sha256', 'room_sha256', 'room_width', 'room_height', 'room_bytes', 'consent_version', 'consented_at', 'status', 'failure_code', 'cleanup_pending', 'dispatch_attempts', 'next_dispatch_at', 'expires_at', 'created_at', 'updated_at', 'generation_scope', 'generation_status', 'generation_next_at', 'generation_polls', 'generation_dispatch_token', 'generation_dispatch_attempts', 'result_sha256', 'result_bytes'];

    protected function casts(): array
    {
        return ['consented_at' => 'datetime', 'expires_at' => 'datetime', 'next_dispatch_at' => 'datetime', 'generation_next_at' => 'datetime', 'cleanup_pending' => 'boolean'];
    }

    public function resultPath(): string
    {
        return 'interior-room/'.$this->id.'-result.jpg';
    }

    public function privatePath(): string
    {
        return 'interior-room/'.$this->id.'.jpg';
    }
}
