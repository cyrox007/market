<?php

namespace App\Services\Product;

use Illuminate\Support\Str;

/** HTML remains the storage format; plain-text line breaks are made explicit. */
class ProductDescriptionHtml
{
    public function forEditor(?string $value): string
    {
        $value = $value ?? '';
        if (! $this->hasContent($value)) {
            // TipTap's DOM parser requires a document body, not an empty string.
            return '<p></p>';
        }

        if ($value === strip_tags($value)) {
            return '<p>'.nl2br(e($value), false).'</p>';
        }

        return $this->sanitize($value);
    }

    public function sanitize(?string $value): string
    {
        $html = Str::sanitizeHtml($value ?? '');

        return $this->containsContent($html) ? $html : '';
    }

    public function hasContent(?string $value): bool
    {
        return $this->containsContent(Str::sanitizeHtml($value ?? ''));
    }

    /**
     * Legacy imports sometimes store escaped paragraph markup rather than HTML.
     * Decode only a recognisable outer block wrapper, at most two layers.
     * Never use the decoded value as HTML without the existing sanitizer.
     */
    public function normalizeLegacyMarkup(string $value): string
    {
        $wrapped = preg_match('~^\s*<p>\s*&(?:amp;)?(?:lt;|#0*60;|#x0*3c;)~i', $value) === 1;
        if (! $wrapped && $value !== strip_tags($value)) {
            return $value;
        }

        $candidate = $value;
        // Accept only complete block markup. Ordinary entity text such as
        // dimensions or literal inline notation keeps its original meaning.
        $block = '<(p|div|h[1-6]|ul|ol|table)\b[^>]*>.*</\1>';
        $pattern = $wrapped ? '~^\s*<p>\s*'.$block.'\s*</p>\s*$~isu' : '~^\s*'.$block.'\s*$~isu';
        for ($level = 0; $level < 2; $level++) {
            $decoded = html_entity_decode($candidate, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $candidate) {
                break;
            }
            if (preg_match($pattern, $decoded) === 1) {
                return $decoded;
            }
            $candidate = $decoded;
        }

        return $value;
    }

    public function forStorefront(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $html = $this->sanitize($this->normalizeLegacyMarkup($value));

        return $html !== '' ? $html : null;
    }

    /** Category summaries are deliberately rendered as plain text. */
    public function categoryDisplayText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = $this->normalizeLegacyMarkup($value);
        if ($normalized === strip_tags($normalized)) {
            return null; // preserve legacy plain-text title/body contract
        }

        $html = $this->sanitize($normalized);
        $html = preg_replace('~<br\b[^>]*>|</(?:p|div|li|h[1-6])\s*>~i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\n[\h\n]+/u', "\n", $text) ?? $text);
    }

    private function containsContent(string $html): bool
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\s\p{Z}\x{200B}-\x{200D}\x{FEFF}]+/u', '', $text);

        return $text !== null && $text !== ''
            || preg_match('/<(?:img|video|audio|iframe)\b[^>]*\bsrc\s*=\s*["\']?[^"\'\s>]+/iu', $html) === 1;
    }
}
