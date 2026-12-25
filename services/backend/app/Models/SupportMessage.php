<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SupportMessage extends Model
{
    protected $fillable = ['conversation_id', 'author', 'sender_id', 'nonce', 'body', 'risk_score', 'risk_reasons', 'features'];
    protected $hidden = ['features', 'risk_reasons', 'risk_score', 'sender_id', 'nonce'];
    public static function reasonLabel(string $reason): string
    {
        return ['frequent_messages'=>'частые сообщения','repeated_messages'=>'повторы','many_links'=>'много ссылок',
            'unsolicited_promotion'=>'признаки сторонней рекламы','fraud_warning'=>'подозрительное требование',
            'learned_risk'=>'статистическая оценка','classifier_unavailable'=>'статистическая проверка временно недоступна','manual_review'=>'направлено сотрудником','manual_spam'=>'подтверждено сотрудником'][$reason] ?? 'прочий признак';
    }
    protected function casts(): array { return ['sender_id' => 'integer', 'risk_reasons' => 'array', 'features' => 'array']; }
}
