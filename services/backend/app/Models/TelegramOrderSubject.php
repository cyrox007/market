<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TelegramOrderSubject extends Model
{
    protected $fillable = ['subject_digest','bot_id','profile','destination','state','generation','after_event_id','consented_at'];
    protected $hidden = ['subject_digest','bot_id','destination','generation','after_event_id','consented_at'];
    protected function casts(): array
    {
        return ['bot_id'=>'integer','destination'=>'encrypted','after_event_id'=>'integer','consented_at'=>'datetime'];
    }
}
