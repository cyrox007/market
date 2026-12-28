<?php

namespace App\Services\Interior\Generation;

use App\Services\Interior\VisualizationProvider;
use InvalidArgumentException;

/** Deployment-only pilot; credentials are never part of API responses or queue payloads. */
final class GenerationConfiguration implements VisualizationProvider
{
    public function settings(): ?array
    {
        if (config('interior_visualization.enabled') !== true || config('interior_visualization.generation.enabled') !== true || ! extension_loaded('curl') || ! extension_loaded('gd') || ! extension_loaded('exif')) {
            return null;
        }
        $c = config('interior_visualization.generation');
        if (($c['provider'] ?? null) !== 'qwen' || ! is_string($c['key'] ?? null) || ! preg_match('/^[!-~]{12,512}$/D', $c['key'])
            || ! is_int($c['daily_limit'] ?? null) || $c['daily_limit'] < 1 || $c['daily_limit'] > 20
            || ! is_string($c['result_hosts'] ?? null)) {
            return null;
        }
        $hosts = array_unique(array_map('trim', explode(',', $c['result_hosts'])));
        if (! $hosts || count($hosts) > 5) {
            return null;
        }
        foreach ($hosts as $host) {
            // Approved exact Alibaba OSS host only, not a wildcard, custom domain, URL or IP literal.
            if (! preg_match('/^[a-z0-9][a-z0-9.-]{1,180}\.oss-[a-z0-9-]+\.aliyuncs\.com$/D', $host)) {
                return null;
            }
        }
        try {
            $profile = hash('sha256', (string) ($c['credential_profile'] ?? '')."\0".$c['key']);
            if (! preg_match('/^[a-z0-9._-]{1,64}$/D', (string) ($c['credential_profile'] ?? ''))) {
                return null;
            }
            $scope = QwenImageAdapter::scope((string) ($c['workspace'] ?? ''), (string) ($c['region'] ?? ''), (string) ($c['model'] ?? ''), $profile);
        } catch (InvalidArgumentException) {
            return null;
        }
        // Consent also binds the configured result destination list; never silently change provider context.
        sort($hosts);

        return $c + ['hosts' => array_values($hosts), 'provider_scope' => $scope, 'adapter_profile' => $profile, 'consent_scope' => hash('sha256', json_encode([$scope, $hosts, 'room-generation-v1'], JSON_THROW_ON_ERROR))];
    }

    public function availability(): string
    {
        return config('interior_visualization.enabled') !== true ? 'disabled' : ($this->settings() === null ? 'unconfigured' : 'available');
    }

    public function consentVersion(): string
    {
        $settings = $this->settings();

        return $settings ? 'room-gen-v1-'.substr($settings['consent_scope'], 0, 24) : (string) config('interior_visualization.consent_version');
    }

    public function consentDescription(): string
    {
        $settings = $this->settings();

        return $settings ? 'Согласен на передачу нормализованного фото комнаты и фото выбранного товара сервису Alibaba Cloud Qwen ('.$settings['region'].') для одной приблизительной визуализации. Локальные фото и результат доступны только в моём аккаунте и удаляются через 24 часа или по моему запросу. Удаление на сайте не отзывает уже начатую внешнюю обработку.'
            : 'Фото используется только для локальной подготовки, не отправляется наружу. Доступ истекает через 24 часа, после чего файл удаляется плановой очисткой; его можно удалить раньше. Генерация недоступна.';
    }
}
