<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** F03 annotation, independent of the legacy binary training sample. Not a public serializable record. */
final class SupportDatasetSample extends Model
{
    protected $primaryKey = 'conversation_id';
    public $incrementing = false;
    protected $fillable = ['conversation_id', 'purpose', 'safety', 'reason', 'partition', 'dataset_version', 'revision', 'source_message_id', 'signals', 'expires_at'];
    protected $hidden = ['conversation_id', 'purpose', 'safety', 'reason', 'partition', 'dataset_version', 'revision', 'source_message_id', 'signals', 'expires_at', 'created_at', 'updated_at'];

    public function conversation(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(SupportConversation::class); }

    protected function casts(): array
    {
        return ['revision' => 'integer', 'source_message_id' => 'integer', 'dataset_version' => 'integer', 'signals' => 'array', 'expires_at' => 'datetime'];
    }
}
