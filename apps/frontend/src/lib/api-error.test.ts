import { describe, expect, it } from 'vitest';
import {
  apiErrorMessage,
  clearRateLimitCooldowns,
  getRateLimitCooldownMs,
  parseRetryAfter,
  rememberRateLimitCooldown,
} from './api-error';

describe('текст ошибки API', () => {
  it('сообщение бэка — в первую очередь', () => {
    expect(apiErrorMessage({ data: { message: 'Нет на складе' } }, 'Ошибка')).toBe('Нет на складе');
  });

  it('без сообщения бэка — запасной; технический текст Error не показываем', () => {
    expect(apiErrorMessage(new Error('API Error: 500 Server Error'), 'Ошибка')).toBe('Ошибка');
    expect(apiErrorMessage(undefined, 'Ошибка')).toBe('Ошибка');
    expect(apiErrorMessage({ data: {} }, 'Ошибка')).toBe('Ошибка');
  });

  it('добавляет точный срок ожидания для 429', () => {
    expect(apiErrorMessage({
      status: 429,
      retryAfter: 45,
      data: { message: 'Слишком много запросов.' },
    }, 'Ошибка')).toBe('Слишком много запросов. Повторите не раньше чем через 45 сек.');

    expect(apiErrorMessage({
      status: 429,
      retryAfter: 90,
      data: { message: 'Слишком много запросов.' },
    }, 'Ошибка')).toBe('Слишком много запросов. Повторите не раньше чем через 1 мин. 30 сек.');
  });

  it('не строка вместо сообщения — запасной текст', () => {
    expect(apiErrorMessage({ data: { message: { a: 1 } } }, 'Ошибка')).toBe('Ошибка');
  });
});

describe('Retry-After', () => {
  it('разбирает задержку в секундах из заголовка и JSON', () => {
    expect(parseRetryAfter('45', null, 1_000)).toBe(45_000);
    expect(parseRetryAfter(null, 30, 1_000)).toBe(30_000);
  });

  it('разбирает HTTP-date и ограничивает нулевое ожидание минимумом в секунду', () => {
    expect(parseRetryAfter(new Date(46_000).toUTCString(), null, 1_000)).toBe(45_000);
    expect(parseRetryAfter('0', null, 1_000)).toBe(1_000);
  });

  it('использует безопасный fallback, если сервер не передал время ожидания', () => {
    expect(parseRetryAfter(null, null, 1_000)).toBe(60_000);
  });
});

describe('клиентский cooldown rate-limit групп', () => {
  it('объединяет адресные GET-маршруты в один лимит', () => {
    rememberRateLimitCooldown('/localities/regions', 'GET', 45_000, 1_000);
    expect(getRateLimitCooldownMs('/address-directory/streets?q=Липецк', 'GET', 1_000)).toBe(45_000);
    expect(getRateLimitCooldownMs('/stores/current', 'GET', 1_000)).toBe(45_000);
    clearRateLimitCooldowns();
  });

  it('не объединяет разные группы ограничений', () => {
    rememberRateLimitCooldown('/localities/detect', 'POST', 30_000, 1_000);
    expect(getRateLimitCooldownMs('/localities/regions', 'GET', 1_000)).toBe(0);
    expect(getRateLimitCooldownMs('/localities/detect', 'POST', 1_000)).toBe(30_000);
    clearRateLimitCooldowns();
  });
});
