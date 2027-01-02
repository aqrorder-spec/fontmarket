<?php

declare(strict_types=1);

namespace Modules\Content\Domain;

/**
 * CNT-001 — the strict HTML sanitizer (anti-XSS), the SSOT's own
 * control. A hand-rolled ELEMENT WHITELIST with zero new dependencies
 * (composer is locked): everything not on the list strips to its text
 * content; the text itself is entity-normalized and re-escaped so no
 * raw angle bracket ever survives.
 *
 * The whitelist (the FAIL-CLOSED MVP default):
 *   p, br, strong, em, u, s, h2, h3, h4, ul, ol, li, blockquote,
 *   code, pre  — no attributes at all;
 *   a           — href http/https/mailto ONLY (javascript:/data: and
 *                 every other scheme drops the whole tag), rel forced
 *                 to "noopener nofollow".
 *
 * Everything else is NOT allowed — script/style/iframe/form/object/
 * embed/img/audio/video/svg/math/link/meta/base AND every unknown
 * element; on* attributes; class/id/style. img/embeds are absent BY
 * DESIGN: the embed/media allowlist is DEC-021's own question — any
 * choice beyond "none" would be an invented policy (the batch plan's
 * own boundary).
 *
 * Dangerous BLOCKS (script/style/iframe/head-elements) are removed
 * WITH their content; an unknown-but-harmless element strips its tags
 * and keeps the text.
 *
 * @covers CNT-001
 */
final class SanitizedHtml
{
    /** @var list<string> elements allowed WITHOUT any attribute */
    private const PLAIN_ELEMENTS = [
        'p', 'br', 'strong', 'em', 'u', 's', 'h2', 'h3', 'h4',
        'ul', 'ol', 'li', 'blockquote', 'code', 'pre',
    ];

    /** @var list<string> elements removed WITH their content (their body is never text) */
    private const REMOVED_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math',
        'template', 'noscript', 'form', 'textarea', 'select', 'title',
        'head', 'link', 'meta', 'base',
    ];

    private const URL_SCHEMES = ['http://', 'https://', 'mailto:'];

    /**
     * The strict whitelist pass. Returns the SANITIZED HTML (the only
     * form ever persisted — raw input never reaches storage).
     */
    public static function sanitize(string $html): string
    {
        // (1) Comments and dangerous blocks — removed WITH their content.
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? '';

        foreach (self::REMOVED_WITH_CONTENT as $element) {
            $html = preg_replace(
                '/<' . $element . '\b[^>]*>.*?<\/' . $element . '\s*>/is',
                '',
                $html,
            ) ?? '';
            // The self-contained/unclosed remainder (e.g. <svg .../>).
            $html = preg_replace('/<' . $element . '\b[^>]*\/?>/i', '', $html) ?? '';
        }

        // (2) Normalize entities first so the text escape is one form.
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // (3) Tokenize: every tag is either rebuilt from the whitelist or
        // dropped; the text between tags is escaped.
        $result  = '';
        $cursor  = 0;
        $anchorOpen = false; // orphan </a> (its opening dropped) is dropped too

        while (preg_match('/<([a-zA-Z][a-zA-Z0-9-]*)([^>]*)>|<\/([a-zA-Z][a-zA-Z0-9-]*)\s*>/', $html, $tag, PREG_OFFSET_CAPTURE, $cursor) === 1) {
            $before = substr($html, $cursor, $tag[0][1] - $cursor);
            $result .= self::escapeText($before);

            $isClosing = isset($tag[3][0]) && $tag[3][0] !== '';
            $name      = strtolower($isClosing ? (string) $tag[3][0] : (string) $tag[1][0]);

            if ($name === 'a') {
                if ($isClosing) {
                    if ($anchorOpen) {
                        $result     .= '</a>';
                        $anchorOpen = false;
                    }
                } else {
                    $rebuilt = self::rebuildAnchor((string) $tag[0][0]);

                    if ($rebuilt !== '') {
                        $result     .= $rebuilt;
                        $anchorOpen  = true;
                    }
                }
            } elseif (in_array($name, self::PLAIN_ELEMENTS, true)) {
                $result .= $isClosing ? '</' . $name . '>' : '<' . $name . '>';
            }
            // Not whitelisted: the tag drops, the text stays (escaped).

            $cursor = $tag[0][1] + strlen($tag[0][0]);
        }

        $result .= self::escapeText(substr($html, $cursor));

        return trim($result);
    }

    private static function rebuildAnchor(string $rawTag): string
    {
        if (preg_match('/href\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $rawTag, $href) !== 1) {
            return ''; // an anchor without an href carries nothing — drop it
        }

        $url = trim($href[2] ?? ($href[3] ?? ''));

        foreach (self::URL_SCHEMES as $scheme) {
            if (str_starts_with(strtolower($url), $scheme)) {
                return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" rel="noopener nofollow">';
            }
        }

        // Scheme not on the list (javascript:, data:, vbscript:, …): the
        // whole tag drops — fail-closed, never a bare <a>.
        return '';
    }

    private static function escapeText(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', false);
    }
}
