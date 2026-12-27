<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\UserName;
use App\Models\Settings\PublicAuthSettings;
use App\Rules\PhoneNumberRule;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @OA\Tag(
 *     name="Auth",
 *     description="Аутентификация и управление пользователем"
 * )
 */
class AuthController extends Controller
{
    public function startRegistration(Request $request, \App\Services\Account\RegistrationDrafts $drafts): JsonResponse
    {
        return $this->registrationStep(function () use ($request, $drafts): array {
            $data = $request->validate([
                'email' => ['required', 'email', 'max:255'],
                'password' => ['required', 'string', 'min:8', 'max:72', 'confirmed'],
                'accept_privacy' => ['required', 'accepted'],
                'accept_terms' => ['required', 'accepted'],
            ]);
            $privacy = (string) config('registration.privacy_version');
            $terms = (string) config('registration.terms_version');
            abort_if($privacy === '' || $terms === '', 503, 'Документы регистрации временно недоступны.');
            $email = \App\Services\Account\AccountEmail::normalize($data['email']);
            $this->limitRegistrationMail($email);

            $draft = $drafts->create($email, $data['password'], $privacy, $terms);

            return [...$draft, ...$drafts->issueCode($draft['registration_id'])];
        });
    }

    public function resendRegistrationCode(Request $request, \App\Services\Account\RegistrationDrafts $drafts): JsonResponse
    {
        return $this->registrationStep(function () use ($request, $drafts): array {
            $id = $request->validate(['registration_id' => ['required', 'string', 'size:64']])['registration_id'];
            $draft = $drafts->read($id);
            if ($draft !== null && $draft['state'] === 'pending') {
                $this->limitRegistrationMail($draft['email']);
            }

            return $drafts->issueCode($id);
        });
    }

    private function limitRegistrationMail(string $email): void
    {
        $key = 'registration:mail:'.hash_hmac('sha256', $email, (string) config('app.key'));
        $limiter = new \Illuminate\Cache\RateLimiter(\Illuminate\Support\Facades\Cache::store('redis'));
        if ($limiter->tooManyAttempts($key, 5) || $limiter->increment($key, 3600) > 5) {
            abort(429, 'Слишком много запросов кода. Попробуйте позже.', [
                'Retry-After' => (string) $limiter->availableIn($key),
            ]);
        }
    }

    public function verifyRegistration(Request $request, \App\Services\Account\RegistrationDrafts $drafts): JsonResponse
    {
        return $this->registrationStep(function () use ($request, $drafts): array {
            $data = $request->validate([
                'registration_id' => ['required', 'string', 'size:64'],
                'code' => ['required', 'string', 'regex:/\A[0-9]{4}\z/'],
            ]);

            return $drafts->verifyCode($data['registration_id'], $data['code']);
        });
    }

    private function registrationStep(\Closure $step): JsonResponse
    {
        abort_unless(config('registration.enabled'), 404);

        if (! PublicAuthSettings::current()->registration_enabled) {
            return response()->json(['message' => 'Регистрация временно отключена.', 'code' => 'public_registration_disabled'], 403);
        }

        return response()->json($step());
    }

    private function registerSingleStep(Request $request): JsonResponse
    {
        $access = PublicAuthSettings::current();
        if (! $access->registration_enabled) {
            return response()->json(['message' => 'Регистрация временно отключена.', 'code' => 'public_registration_disabled'], 403);
        }
        // Нормализуем до валидации: уникальность и проверка формата — по каноничному виду.
        $request->merge(['phone' => PhoneNumber::normalize($request->input('phone'))]);

        $structured = $request->exists('first_name')
            || $request->exists('last_name')
            || $request->exists('patronymic');

        $validated = $request->validate([
            'name' => [$structured ? 'prohibited' : 'required', 'string', 'max:255'],
            'first_name' => [$structured ? 'required' : 'prohibited', 'string', 'max:255'],
            'last_name' => [$structured ? 'required' : 'prohibited', 'string', 'max:255'],
            'patronymic' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            'phone' => ['required', new PhoneNumberRule, 'unique:users,phone'],
        ]);

        $parts = $structured ? $this->normalizeNameParts($validated) : null;
        $name = $parts
            ? $this->validatedFullName($parts)
            : (UserName::normalize($validated['name']) ?? '');

        $user = User::create([
            'name' => $name,
            'first_name' => $parts['first_name'] ?? null,
            'last_name' => $parts['last_name'] ?? null,
            'patronymic' => $parts['patronymic'] ?? null,
            'email' => $validated['email'],
            'password' => $validated['password'], // casts() => hashed
            'phone' => $validated['phone'] ?? null,
        ]);

        // Используем session-based аутентификацию для cookie-based auth
        if ($access->login_enabled) {
            Auth::guard('web')->login($user);
        }

        app(\App\Services\Account\AccountEmail::class)->issue($user);

        return response()->json([
            'authenticated' => $access->login_enabled,
            'user' => $this->userPayload($user),
        ], 201);
    }

    /**
     * @OA\Post(
     *     path="/api/v1/auth/register",
     *     operationId="register",
     *     summary="Регистрация нового пользователя",
     *     description="Завершает регистрацию после подтверждения почты и открывает сессию, если вход разрешён",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"registration_id", "first_name", "last_name", "phone"},
     *             @OA\Property(property="registration_id", type="string", description="Идентификатор подтверждённой попытки регистрации"),
     *             @OA\Property(property="first_name", type="string", example="Иван"),
     *             @OA\Property(property="last_name", type="string", example="Петров"),
     *             @OA\Property(property="patronymic", type="string", nullable=true, example="Иванович"),
     *             @OA\Property(property="phone", type="string", example="+7 (999) 123-45-67"),
     *             @OA\Property(property="email_promotions", type="boolean", description="Необязательный явный выбор после подтверждения email")
     *         )
     *     ),
     *     @OA\Response(
     *         response=201,
     *         description="Пользователь успешно зарегистрирован",
     *         @OA\JsonContent(
     *             @OA\Property(property="authenticated", type="boolean"),
     *             @OA\Property(property="user", type="object",
     *                 @OA\Property(property="id", type="integer", example=1),
     *                 @OA\Property(property="name", type="string", example="Иван Иванов"),
     *                 @OA\Property(property="first_name", type="string", nullable=true, example="Иван"),
     *                 @OA\Property(property="last_name", type="string", nullable=true, example="Петров"),
     *                 @OA\Property(property="patronymic", type="string", nullable=true, example="Иванович"),
     *                 @OA\Property(property="email", type="string", example="user@example.com"),
     *                 @OA\Property(property="phone", type="string", nullable=true, example="+7 (999) 123-45-67")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Ошибка валидации",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="The given data was invalid."),
     *             @OA\Property(property="errors", type="object")
     *         )
     *     )
     * )
     */
    public function register(Request $request): JsonResponse
    {
        if (! config('registration.enabled')) {
            return $this->registerSingleStep($request);
        }

        $access = PublicAuthSettings::current();
        if (! $access->registration_enabled) {
            return response()->json(['message' => 'Регистрация временно отключена.', 'code' => 'public_registration_disabled'], 403);
        }
        $validated = $request->merge([
            'phone' => PhoneNumber::normalize($request->input('phone')),
        ])->validate([
            'registration_id' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'email_promotions' => ['sometimes', 'boolean'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'patronymic' => ['nullable', 'string', 'max:255'],
            'phone' => ['required', new PhoneNumberRule],
        ]);

        $parts = $this->normalizeNameParts($validated);
        $name = $this->validatedFullName($parts);
        $user = app(\App\Services\Account\RegistrationDrafts::class)->complete(
            $validated['registration_id'],
            function (array $draft) use ($validated, $parts, $name): User {
                $identity = validator([
                    'email' => $draft['email'],
                    'phone' => $validated['phone'],
                ], [
                    'email' => ['unique:users,email'],
                    'phone' => ['unique:users,phone'],
                ])->validate();

                $user = new User([...$parts, ...$identity, 'name' => $name]);
                $user->forceFill([
                    'password' => $draft['password_hash'],
                    'email_verified_at' => \Illuminate\Support\Carbon::createFromTimestamp($draft['verified_at'], 'UTC'),
                    'registration_consents' => $draft['consents'] + (array_key_exists('email_promotions', $validated) ? [
                        'marketing_email' => ['accepted' => (bool) $validated['email_promotions'], 'recorded_at' => now()->timestamp],
                    ] : []),
                    ... (array_key_exists('email_promotions', $validated) ? ['email_promotions' => (bool) $validated['email_promotions']] : []),
                ])->save();
                if (array_key_exists('email_promotions', $validated)) {
                    app(\App\Services\Newsletter\GuestConsent::class)->syncAccount($user);
                }

                return $user;
            },
        );

        // Используем session-based аутентификацию для cookie-based auth
        if ($access->login_enabled) {
            Auth::guard('web')->login($user);
        }

        return response()->json([
            'authenticated' => $access->login_enabled,
            'user' => $this->userPayload($user),
        ], 201);
    }

    /**
     * @OA\Post(
     *     path="/api/v1/auth/login",
     *     operationId="login",
     *     summary="Вход в систему",
     *     description="Авторизует пользователя по email и паролю, создает сессию",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"email", "password"},
     *             @OA\Property(property="email", type="string", format="email", example="user@example.com"),
     *             @OA\Property(property="password", type="string", format="password", example="password123")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Успешная авторизация",
     *         @OA\JsonContent(
     *             @OA\Property(property="user", type="object",
     *                 @OA\Property(property="id", type="integer", example=1),
     *                 @OA\Property(property="name", type="string", example="Иван Иванов"),
     *                 @OA\Property(property="first_name", type="string", nullable=true, example="Иван"),
     *                 @OA\Property(property="last_name", type="string", nullable=true, example="Петров"),
     *                 @OA\Property(property="patronymic", type="string", nullable=true, example="Иванович"),
     *                 @OA\Property(property="email", type="string", example="user@example.com"),
     *                 @OA\Property(property="phone", type="string", nullable=true, example="+7 (999) 123-45-67")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Неверные учетные данные",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="The given data was invalid."),
     *             @OA\Property(property="errors", type="object",
     *                 @OA\Property(property="email", type="array", @OA\Items(type="string", example="Неверный email или пароль"))
     *             )
     *         )
     *     )
     * )
     */
    public function login(Request $request): JsonResponse
    {
        if (! PublicAuthSettings::current()->login_enabled) {
            return response()->json(['message' => 'Вход на сайт временно отключён.', 'code' => 'public_login_disabled'], 403);
        }
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        /** @var User|null $user */
        $user = User::where('email', $validated['email'])->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Неверный email или пароль'],
            ]);
        }

        // Используем session-based аутентификацию для cookie-based auth
        Auth::guard('web')->login($user);

        return response()->json([
            'user' => $this->userPayload($user),
        ]);
    }

    /**
     * @OA\Post(
     *     path="/api/v1/auth/logout",
     *     summary="Выход из системы",
     *     description="Завершает сессию пользователя",
     *     tags={"Auth"},
     *     security={{"sanctum": {}}},
     *     @OA\Response(
     *         response=200,
     *         description="Успешный выход",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="OK")
     *         )
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Не авторизован"
     *     )
     * )
     */
    public function logout(Request $request): JsonResponse
    {
        // При sanctum request guard не поддерживает logout().
        // Выполняем logout через web guard для session-based auth.
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'OK',
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/auth/me",
     *     summary="Получить информацию о текущем пользователе",
     *     description="Возвращает данные авторизованного пользователя",
     *     tags={"Auth"},
     *     security={{"sanctum": {}}},
     *     @OA\Response(
     *         response=200,
     *         description="Данные пользователя",
     *         @OA\JsonContent(
     *             @OA\Property(property="user", type="object",
     *                 @OA\Property(property="id", type="integer", example=1),
     *                 @OA\Property(property="name", type="string", example="Иван Иванов"),
     *                 @OA\Property(property="first_name", type="string", nullable=true, example="Иван"),
     *                 @OA\Property(property="last_name", type="string", nullable=true, example="Петров"),
     *                 @OA\Property(property="patronymic", type="string", nullable=true, example="Иванович"),
     *                 @OA\Property(property="email", type="string", example="user@example.com"),
     *                 @OA\Property(property="phone", type="string", nullable=true, example="+7 (999) 123-45-67")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Гость (не авторизован)",
     *         @OA\JsonContent(
     *             @OA\Property(property="user", type="null", nullable=true, example=null)
     *         )
     *     )
     * )
     */
    public function me(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::guard('web')->user();

        if (!$user) {
            return response()->json([
                'user' => null,
            ]);
        }

        return response()->json([
            'user' => $this->userPayload($user),
        ]);
    }

    /**
     * @OA\Put(
     *     path="/api/v1/auth/profile",
     *     summary="Обновить профиль пользователя",
     *     description="Обновляет структурированное ФИО либо старое поле name, а также телефон",
     *     tags={"Auth"},
     *     security={{"sanctum": {}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="name", type="string", example="Иван Петров", description="Устаревший формат: несовместим с одновременной передачей частей ФИО"),
     *             @OA\Property(property="first_name", type="string", example="Иван"),
     *             @OA\Property(property="last_name", type="string", example="Петров"),
     *             @OA\Property(property="patronymic", type="string", nullable=true, example="Иванович"),
     *             @OA\Property(property="phone", type="string", nullable=true, example="+7 (999) 123-45-67")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Профиль обновлен",
     *         @OA\JsonContent(
     *             @OA\Property(property="user", type="object",
     *                 @OA\Property(property="id", type="integer", example=1),
     *                 @OA\Property(property="name", type="string", example="Иван Петров"),
     *                 @OA\Property(property="first_name", type="string", nullable=true, example="Иван"),
     *                 @OA\Property(property="last_name", type="string", nullable=true, example="Петров"),
     *                 @OA\Property(property="patronymic", type="string", nullable=true, example="Иванович"),
     *                 @OA\Property(property="email", type="string", example="user@example.com"),
     *                 @OA\Property(property="phone", type="string", nullable=true, example="+7 (999) 123-45-67")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Не авторизован"
     *     )
     * )
     */
    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::guard('web')->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated',
            ], 401);
        }

        // Нормализуем до валидации, уникальность — по каноничному виду, игнорируя себя.
        if ($request->has('phone')) {
            $request->merge(['phone' => PhoneNumber::normalize($request->input('phone'))]);
        }

        $structured = $request->exists('first_name')
            || $request->exists('last_name')
            || $request->exists('patronymic');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['prohibited'],
            'first_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'patronymic' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'required', new PhoneNumberRule, Rule::unique('users', 'phone')->ignore($user->id)],
        ]);

        if ($structured) {
            if ($request->exists('name')) {
                throw ValidationException::withMessages([
                    'name' => ['Передайте либо полное имя, либо отдельные части ФИО.'],
                ]);
            }

            $parts = $this->normalizeNameParts([
                'first_name' => array_key_exists('first_name', $validated) ? $validated['first_name'] : $user->first_name,
                'last_name' => array_key_exists('last_name', $validated) ? $validated['last_name'] : $user->last_name,
                'patronymic' => array_key_exists('patronymic', $validated) ? $validated['patronymic'] : $user->patronymic,
            ]);
            $this->validatedFullName($parts);
            $validated = array_merge($validated, $parts);
        }

        $user->fill($validated);
        $user->save();

        return response()->json([
            'user' => $this->userPayload($user),
        ]);
    }

    /**
     * @OA\Put(
     *     path="/api/v1/auth/password",
     *     summary="Изменить пароль",
     *     description="Изменяет пароль пользователя",
     *     tags={"Auth"},
     *     security={{"sanctum": {}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"current_password", "password", "password_confirmation"},
     *             @OA\Property(property="current_password", type="string", format="password", example="oldpassword123"),
     *             @OA\Property(property="password", type="string", format="password", example="newpassword123", minLength=8),
     *             @OA\Property(property="password_confirmation", type="string", format="password", example="newpassword123")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Пароль успешно изменен",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Пароль успешно изменен")
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Ошибка валидации или неверный текущий пароль"
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Не авторизован"
     *     )
     * )
     */
    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        /** @var User $user */
        $user = Auth::guard('web')->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated',
            ], 401);
        }

        if (!Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Текущий пароль неверен'],
            ]);
        }

        $user->password = $validated['password']; // casts() => hashed
        $user->save();

        return response()->json([
            'message' => 'Пароль успешно изменен',
        ]);
    }
    /**
     * @OA\Post(
     *     path="/api/v1/auth/forgot-password",
     *     summary="Отправка ссылки для восстановления пароля",
     *     description="Отправляет email со ссылкой для сброса пароля. Не раскрывает, существует ли email.",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"email"},
     *             @OA\Property(property="email", type="string", format="email", example="user@example.com")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Ссылка для сброса пароля отправлена",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="message", type="string", example="Если email существует, мы отправили ссылку для восстановления пароля")
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Ошибка валидации",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="string", example="error"),
     *             @OA\Property(property="message", type="string", example="Неверный email")
     *         )
     *     )
     * )
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $status = Password::sendResetLink($request->only('email'));

        return response()->json([
            'status' => 'success',
            'message' => __('If your email exists, we have sent a password reset link.')
        ]);
    }

    /**
     * @OA\Post(
     *     path="/api/v1/auth/reset-password",
     *     summary="Сброс пароля по токену",
     *     description="Сбрасывает пароль по токену из письма восстановления",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"token","email","password","password_confirmation"},
     *             @OA\Property(property="token", type="string", example="token_from_email"),
     *             @OA\Property(property="email", type="string", format="email", example="user@example.com"),
     *             @OA\Property(property="password", type="string", format="password", example="newpassword123", minLength=8),
     *             @OA\Property(property="password_confirmation", type="string", format="password", example="newpassword123")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Пароль успешно сброшен",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="message", type="string", example="Пароль успешно сброшен")
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Ошибка токена или валидации",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="string", example="error"),
     *             @OA\Property(property="message", type="string", example="Токен недействителен или пароль не соответствует требованиям")
     *         )
     *     )
     * )
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->password = $password; // Хэшируется автоматически через cast
                $user->setRememberToken(Str::random(60));
                $user->save();
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return response()->json([
                'status' => 'success',
                'message' => __('Пароль успешно сброшен')
            ]);
        }

        return response()->json([
            'status' => 'error',
            'message' => __('Токен недействителен или пароль не соответствует требованиям')
        ], 422);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/auth/notification-settings",
     *     summary="Получить настройки уведомлений",
     *     description="Возвращает текущие настройки уведомлений пользователя",
     *     tags={"Auth"},
     *     security={{"sanctum": {}}},
     *     @OA\Response(
     *         response=200,
     *         description="Настройки уведомлений",
     *         @OA\JsonContent(
     *             @OA\Property(property="settings", type="object",
     *                 @OA\Property(property="email_order_notifications", type="boolean", example=true),
     *                 @OA\Property(property="email_promotions", type="boolean", example=true),
     *                 @OA\Property(property="sms_order_notifications", type="boolean", example=true),
     *                 @OA\Property(property="push_notifications", type="boolean", example=false),
     *                 @OA\Property(property="new_product_notifications", type="boolean", example=true)
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Не авторизован"
     *     )
     * )
     */
    public function getNotificationSettings(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::guard('web')->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated',
            ], 401);
        }

        return response()->json([
            'settings' => [
                'email_order_notifications' => $user->email_order_notifications ?? true,
                'email_promotions' => $user->email_promotions ?? false,
                'sms_order_notifications' => $user->sms_order_notifications ?? true,
                'push_notifications' => $user->push_notifications ?? false,
                'new_product_notifications' => $user->new_product_notifications ?? true,
            ],
        ]);
    }

    /**
     * @OA\Put(
     *     path="/api/v1/auth/notification-settings",
     *     summary="Обновить настройки уведомлений",
     *     description="Обновляет настройки уведомлений пользователя",
     *     tags={"Auth"},
     *     security={{"sanctum": {}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="email_order_notifications", type="boolean", example=true),
     *                 @OA\Property(property="email_promotions", type="boolean", example=true),
     *             @OA\Property(property="sms_order_notifications", type="boolean", example=true),
     *             @OA\Property(property="push_notifications", type="boolean", example=false),
     *             @OA\Property(property="new_product_notifications", type="boolean", example=true)
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Настройки обновлены",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Настройки уведомлений обновлены"),
     *             @OA\Property(property="settings", type="object",
     *                 @OA\Property(property="email_order_notifications", type="boolean", example=true),
     *                 @OA\Property(property="email_promotions", type="boolean", example=true),
     *                 @OA\Property(property="sms_order_notifications", type="boolean", example=true),
     *                 @OA\Property(property="push_notifications", type="boolean", example=false),
     *                 @OA\Property(property="new_product_notifications", type="boolean", example=true)
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Не авторизован"
     *     )
     * )
     */
    public function updateNotificationSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email_order_notifications' => 'sometimes|boolean',
            'email_promotions' => 'sometimes|boolean',
            'sms_order_notifications' => 'sometimes|boolean',
            'push_notifications' => 'sometimes|boolean',
            'new_product_notifications' => 'sometimes|boolean',
        ]);

        /** @var User $user */
        $user = Auth::guard('web')->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated',
            ], 401);
        }

        if (array_key_exists('email_promotions', $validated) && $validated['email_promotions'] && ! $user->email_verified_at) {
            throw ValidationException::withMessages(['email_promotions' => 'Сначала подтвердите адрес электронной почты.']);
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($user, $validated): void {
            if (array_key_exists('push_notifications', $validated)) {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $user->refresh();
            }
            $user->fill($validated);
            $user->save();
            // Явная отписка должна применяться даже при прежнем false в профиле.
            if (array_key_exists('email_promotions', $validated)) { app(\App\Services\Newsletter\GuestConsent::class)->syncAccount($user); }
            if (array_key_exists('push_notifications', $validated) && ! $validated['push_notifications']) {
                app(\App\Services\CustomerNotifications\WebPush\PushChannel::class)->revokeAccount((int) $user->id);
            }
        });

        return response()->json([
            'message' => 'Настройки уведомлений обновлены',
            'settings' => [
                'email_order_notifications' => $user->email_order_notifications,
                'email_promotions' => $user->email_promotions,
                'sms_order_notifications' => $user->sms_order_notifications,
                'push_notifications' => $user->push_notifications,
                'new_product_notifications' => $user->new_product_notifications,
            ],
        ]);
    }
    /**
     * @return array{first_name: ?string, last_name: ?string, patronymic: ?string}
     */
    private function normalizeNameParts(array $parts): array
    {
        return [
            'first_name' => UserName::normalize($parts['first_name'] ?? null),
            'last_name' => UserName::normalize($parts['last_name'] ?? null),
            'patronymic' => UserName::normalize($parts['patronymic'] ?? null),
        ];
    }

    private function validatedFullName(array $parts): string
    {
        if (! $parts['first_name'] || ! $parts['last_name']) {
            throw ValidationException::withMessages([
                'first_name' => ['Укажите имя и фамилию.'],
                'last_name' => ['Укажите имя и фамилию.'],
            ]);
        }

        $fullName = UserName::format($parts['first_name'], $parts['last_name'], $parts['patronymic']);
        if (mb_strlen($fullName) > 255) {
            throw ValidationException::withMessages([
                'last_name' => ['Полное ФИО не должно превышать 255 символов.'],
            ]);
        }

        return $fullName;
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'patronymic' => $user->patronymic,
            'email' => $user->email,
            'phone' => $user->phone,
            'email_verified_at' => $user->email_verified_at?->toISOString(),
            'is_email_verified' => $user->email_verified_at !== null,
        ];
    }
}
