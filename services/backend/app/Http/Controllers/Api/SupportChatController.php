<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Services\SupportChat\Conversations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class SupportChatController extends Controller
{
    public function __construct(private Conversations $conversations) {}

    public function session(Request $request): JsonResponse
    {
        $owner = $this->owner($request);
        $session = $request->session();
        if (! $session->has('support_secret')) { $session->put('support_secret', bin2hex(random_bytes(32))); }
        if (! $session->has('support_csrf')) { $session->put('support_csrf', bin2hex(random_bytes(32))); }
        $guest = $this->guest($request);
        if ($owner !== null) { $this->conversations->claimGuest($owner, $guest); }
        $challenge = null;
        if ($owner === null && ! $session->get('support_verified')) {
            $a = random_int(2, 9); $b = random_int(2, 9);
            $id = bin2hex(random_bytes(16));
            $session->put('support_challenge', ['id' => $id, 'answer' => $a + $b, 'expires' => now()->addMinutes(10)->timestamp]);
            $challenge = ['id' => $id, 'question' => 'Сколько будет '.$a.' + '.$b.'?'];
        }
        return $this->json(['csrf' => $session->get('support_csrf'), 'authenticated' => $owner !== null, 'challenge' => $challenge]);
    }

    public function index(Request $request): JsonResponse
    {
        [$owner, $guest] = $this->identity($request);
        $input = $request->validate(['before' => 'sometimes|integer|min:1']);
        $rows = SupportConversation::query()->customer($owner, $guest)->when(isset($input['before']), fn ($q) => $q->where('id', '<', $input['before']))
            ->orderByDesc('id')->limit(31)->get();
        return $this->json(['data' => $rows->take(30)->map(fn ($row) => $this->conversation($row))->values(),
            'next_before' => $rows->count() > 30 ? (string) $rows[29]->id : null]);
    }

    public function store(Request $request): JsonResponse
    {
        [$owner, $guest] = $this->identity($request, true);
        $data = $this->text($request, true);
        $key = $this->conversations->creationKey($owner, $guest, $data['nonce']);
        $existing = SupportConversation::query()->customer($owner, $guest)->where('creation_key', $key)->first();
        $guestContact = null;
        if (! $existing) {
            if ($owner === null) { $guestContact = $this->guestContact($request); }
            $this->rate($request, $owner, $guest, 'create', $owner === null ? 3 : 8, 3600);
            if ($owner === null && ! $request->session()->get('support_verified')) { $this->verifyChallenge($request, $data); }
        }
        $row = $this->conversations->start($owner, $guest, $data['body'], $data['nonce'], $guestContact);
        if ($owner === null) { $request->session()->put('support_verified', true); $request->session()->forget('support_challenge'); }
        return $this->json(['conversation' => $this->conversation($row)], $existing ? 200 : 201);
    }

    public function message(Request $request, int $id): JsonResponse
    {
        [$owner, $guest] = $this->identity($request, true);
        $data = $this->text($request);
        $row = SupportConversation::query()->customer($owner, $guest)->findOrFail($id);
        if (! $row->messages()->where('nonce', $data['nonce'])->exists()) {
            $this->rate($request, $owner, $guest, 'message', $owner === null ? 6 : 12, 60);
        }
        $message = $this->conversations->customerMessage($id, $owner, $guest, $data['body'], $data['nonce']);
        return $this->json(['message' => $this->messageData($message)]);
    }

    public function read(Request $request, int $id): JsonResponse
    {
        [$owner, $guest] = $this->identity($request, true);
        $data = $request->validate(['cursor' => 'required|integer|min:1']);
        $this->conversations->markCustomerRead($id, $owner, $guest, (int) $data['cursor']);
        return $this->json(['ok' => true]);
    }

    public function messages(Request $request, int $id): Response
    {
        [$owner, $guest] = $this->identity($request);
        $args = $request->validate(['before' => 'sometimes|integer|min:1', 'after' => 'sometimes|integer|min:0',
            'state' => 'sometimes|in:new,in_progress,closed,spam', 'wait' => 'sometimes|integer|min:0|max:20']);
        if (isset($args['after'], $args['before'])) { throw ValidationException::withMessages(['after' => 'Нельзя одновременно указать две позиции.']); }
        $conversation = SupportConversation::query()->customer($owner, $guest)->findOrFail($id);
        if (! isset($args['after'])) {
            $messages = $conversation->messages()->when(isset($args['before']), fn ($q) => $q->where('id', '<', $args['before']))->orderByDesc('id')->limit(51)->get();
            return $this->json(['conversation' => $this->conversation($conversation), 'data' => $messages->take(50)->reverse()->values()->map(fn ($message) => $this->messageData($message)),
                'next_before' => $messages->count() > 50 ? (string) $messages[49]->id : null]);
        }
        $after = (int) $args['after'];
        $state = $args['state'] ?? $conversation->state;
        $wait = min(20, max(0, (int) config('support_chat.long_poll_seconds', 15)), (int) ($args['wait'] ?? 15));
        $fetch = function () use ($id, $owner, $guest, $after): array {
            $row = SupportConversation::query()->customer($owner, $guest)->find($id);
            if (! $row) { return ['conversation' => null, 'data' => [], 'has_more' => false]; }
            $messages = $row->messages()->where('id', '>', $after)->orderBy('id')->limit(51)->get();
            return ['conversation' => $this->conversation($row), 'data' => $messages->take(50)->map(fn ($message) => $this->messageData($message))->values(), 'has_more' => $messages->count() > 50];
        };
        $immediate = $fetch();
        if (! $wait || count($immediate['data']) || ($immediate['conversation']['state'] ?? null) !== $state) { return $this->json($immediate); }
        // StreamedResponse запускает callback уже после завершения middleware и сохранения сессии.
        // В ожидании нет ни транзакции, ни удерживаемого SQL-соединения.
        $sessionId = $request->session()->getId();
        $lease = app(\App\Services\SupportChat\WaitAdmission::class)->acquire($sessionId, $wait);
        if ($lease === null) { return $this->json($immediate + ['poll_after_ms' => 5000]); }
        // Также освобождаем арендованные места, если поток не был вызван или процесс завершает запрос.
        register_shutdown_function([$lease, 'release']);
        $handler = $request->session()->getHandler();
        return response()->stream(function () use ($fetch, $wait, $state, $sessionId, $handler, $lease): void {
            $deadline = microtime(true) + $wait;
            $result = ['conversation' => null, 'data' => [], 'has_more' => false];
            try {
                do {
                    DB::disconnect();
                    usleep(500000);
                    if (connection_aborted()) { return; }
                    // Выход/инвалидация прежней сессии прекращают уже начатое ожидание.
                    if ($handler->read($sessionId) === '') { DB::disconnect(); break; }
                    $result = $fetch();
                    if (count($result['data']) || ($result['conversation']['state'] ?? null) !== $state) { break; }
                } while (microtime(true) < $deadline);
            } catch (\Throwable) {
                $result = ['conversation' => null, 'data' => [], 'retry' => true, 'has_more' => false];
            } finally { $lease->release(); DB::disconnect(); }
            echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }, 200, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'private, no-store', 'Vary' => 'Cookie, Authorization', 'X-Accel-Buffering' => 'no']);
    }

    private function owner(Request $request): ?int
    {
        $user = $request->user('sanctum');
        if ($request->bearerToken() && ! $user) { abort(401); }
        return $user ? (int) $user->id : null;
    }

    private function guest(Request $request): string
    {
        $secret = $request->session()->get('support_secret');
        if (! is_string($secret)) { abort(403, 'Сначала откройте чат.'); }
        return hash_hmac('sha256', $secret, (string) config('app.key'));
    }

    private function identity(Request $request, bool $write = false): array
    {
        $owner = $this->owner($request);
        $guest = $this->guest($request);
        if ($write && (! is_string($request->session()->get('support_csrf')) || ! hash_equals($request->session()->get('support_csrf'), (string) $request->header('X-Support-CSRF')))) {
            abort(403, 'Сеанс чата устарел. Откройте чат повторно.');
        }
        return [$owner, $guest];
    }

    /** Контакты для ответа менеджера, не подтверждение email, не ACL и не подписка. */
    private function guestContact(Request $request): array
    {
        $data = $request->validate([
            'guest_contact' => 'required|array:first_name,last_name,patronymic,email',
            'guest_contact.first_name' => ['required','string','max:80','not_regex:/[\x00-\x1F\x7F<>]/u'],
            'guest_contact.last_name' => ['nullable','string','max:80','not_regex:/[\x00-\x1F\x7F<>]/u'],
            'guest_contact.patronymic' => ['nullable','string','max:80','not_regex:/[\x00-\x1F\x7F<>]/u'],
            'guest_contact.email' => 'required|email:rfc|max:254',
        ], [], [
            'guest_contact.first_name'=>'имя', 'guest_contact.last_name'=>'фамилия',
            'guest_contact.patronymic'=>'отчество', 'guest_contact.email'=>'электронная почта',
        ])['guest_contact'];
        return ['first_name' => trim($data['first_name']), 'last_name' => $data['last_name'] ?? null,
            'patronymic' => $data['patronymic'] ?? null, 'email' => mb_strtolower(trim($data['email']))];
    }

    private function verifyChallenge(Request $request, array $data): void
    {
        $challenge = $request->session()->get('support_challenge');
        if (! is_array($challenge) || $challenge['expires'] < now()->timestamp || ! hash_equals($challenge['id'], (string) ($data['challenge_id'] ?? ''))
            || (int) ($data['answer'] ?? -1) !== $challenge['answer'] || ! empty($data['website'])) {
            throw ValidationException::withMessages(['answer' => 'Проверьте ответ на вопрос или обновите чат.']);
        }
    }

    private function rate(Request $request, ?int $owner, string $guest, string $action, int $limit, int $seconds): void
    {
        $identity = $owner === null ? 'guest:'.$guest : 'owner:'.$owner;
        $keys = ['support:'.$action.':'.$identity];
        if ($owner === null) { $keys[] = 'support:'.$action.':ip:'.hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')); }
        foreach ($keys as $index => $key) {
            $maximum = $index === 0 ? $limit : $limit * 3;
            if (RateLimiter::hit($key, $seconds) > $maximum) {
                abort(response()->json(['message' => 'Слишком много обращений. Повторите позже.'], 429, ['Retry-After' => (string) max(1, RateLimiter::availableIn($key)), 'Cache-Control' => 'private, no-store']));
            }
        }
    }

    private function text(Request $request, bool $create = false): array
    {
        $data = $request->validate(['body' => 'required|string|min:1|max:2000', 'nonce' => 'required|uuid'] + ($create ? [
            'challenge_id' => 'sometimes|string|max:32', 'answer' => 'sometimes|integer|min:0|max:99', 'website' => 'sometimes|nullable|string|max:200',
        ] : []));
        $data['body'] = trim($data['body']);
        if ($data['body'] === '') { throw ValidationException::withMessages(['body' => 'Введите сообщение.']); }
        return $data;
    }

    private function conversation(SupportConversation $row): array
    {
        return ['id' => (string) $row->id, 'state' => $row->state === 'spam' ? 'closed' : $row->state,
            'unread' => $row->last_manager_id > $row->customer_read_id, 'updated_at' => $row->last_message_at->utc()->toIso8601ZuluString()];
    }
    private function messageData(SupportMessage $row): array
    {
        return ['id' => (string) $row->id, 'author' => $row->author, 'body' => $row->body, 'created_at' => $row->created_at->utc()->toIso8601ZuluString()];
    }
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, Authorization');
    }
}
