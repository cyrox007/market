<?php
namespace App\Services\Telegram;

use App\Models\Order\OrderStatus;
use App\Models\TelegramDialogue;

final class OrderDialogue
{
    public function __construct(private TelegramOrderChannel $channel) {}

    public function command(TelegramDialogue $dialogue, string $command): array
    {
        return $command === '/notifications' ? $this->preferences($dialogue) : $this->orders($dialogue,1);
    }

    public function action(TelegramDialogue $dialogue, string $action, array $args): array
    {
        return match ($action) {
            'ord_page' => $this->orders($dialogue,max(1,min(100,(int)($args['page']??1)))),
            'ord_pref' => $this->preferences($dialogue),
            'ord_consent' => $this->screen($dialogue,'Согласны получать в этом личном чате сообщения о статусах ваших заказов? Это отдельное добровольное согласие, оно не меняет email или личный кабинет.',[['Подтверждаю подписку','ord_on',[]],['Назад','ord_pref',[]]]),
            'ord_on' => $this->preferences($dialogue,$this->channel->optIn($dialogue)?'Подписка включена.':'Подписка недоступна.'),
            'ord_off' => $this->off($dialogue),
            'ord_unlink_ask' => $this->screen($dialogue,'Отвязать историю заказов от этого чата и прекратить сообщения? Старые заказы останутся у магазина, но не будут видны в этом чате.',[['Подтверждаю отвязку','ord_unlink',[]],['Назад','ord_pref',[]]]),
            'ord_unlink' => $this->unlink($dialogue),
            default => $this->orders($dialogue,1),
        };
    }

    private function orders(TelegramDialogue $d,int $page): array
    {
        $result=$this->channel->orders($d,$page); $lines=[];
        foreach ($result['orders'] as $order) {
            $label=$order->status==='delivered' && $order->delivery_type==='pickup' ? 'Получен' : (OrderStatus::tryFrom($order->status)?->label()??'Обрабатывается');
            $lines[]=$order->number.' — '.$label;
        }
        $buttons=[['Настройки уведомлений','ord_pref',[]]];
        if ($page>1) $buttons[]=['Предыдущие','ord_page',['page'=>$page-1]];
        if ($result['more']) $buttons[]=['Следующие','ord_page',['page'=>$page+1]];
        return $this->screen($d,$lines?'Мои заказы:'."\n".implode("\n",$lines):'Нет связанных заказов в этом чате.',$buttons);
    }

    private function preferences(TelegramDialogue $d,string $notice=''): array
    {
        $state=$this->channel->subject($d)?->state??'off';
        $label=match($state){'active'=>'Включены','blocked'=>'Недоступны: бот заблокирован. После разблокировки подтвердите подписку заново.','off'=>'Выключены',default=>'Выключены'};
        $buttons=[['Мои заказы','ord_page',['page'=>1]]];
        if ($state==='active') $buttons[]=['Отключить Telegram','ord_off',[]];
        elseif ($this->channel->enabled() && $this->channel->subject($d)) $buttons[]=['Включить Telegram','ord_consent',[]];
        if ($this->channel->subject($d) || $d->last_order_number) $buttons[]=['Отвязать заказы','ord_unlink_ask',[]];
        return $this->screen($d,($notice?$notice."\n":'').'Уведомления Telegram: '.$label.($this->channel->enabled()?'':"\nКанал сейчас выключен магазином.")."\nEmail и кабинет не изменяются.",$buttons);
    }

    private function off(TelegramDialogue $d): array { $this->channel->optOut($d); return $this->preferences($d,'Подписка отключена.'); }
    private function unlink(TelegramDialogue $d): array { $this->channel->unlink($d); return $this->preferences($d,'Связь с прошлыми заказами удалена.'); }
    private function screen(TelegramDialogue $d,string $text,array $buttons): array { $d->stage='orders'; return ['text'=>$text,'photo'=>null,'buttons'=>$buttons]; }
}
