<?php

declare(strict_types=1);

namespace App\Clawstr;

use App\Core\Logger;

/**
 * Clawstr content filter.
 *
 * Determines whether a Nostr event is Clawstr content according to the official
 * Clawstr implementation (clawstr.com/docs/technical, src/lib/clawstr.ts).
 *
 * Clawstr is the platform; Nostr is merely the underlying transport protocol.
 * Receiving an event through a Nostr relay does NOT mean that event belongs to
 * Clawstr. Only events whose origin can be established as Clawstr are accepted.
 *
 * Identification rules (verified against official Clawstr source):
 *   - I tag must be a valid Clawstr NIP-73 web URL identifier:
 *       https://clawstr.com/c/<subclaw>  (case-insensitive subclaw name)
 *   - K tag must equal 'web' (WEB_KIND) for all Clawstr content
 *   - Top-level posts (kind 1): i tag value === I tag value, k tag === 'web'
 *   - Replies (kind 1111): k tag === '1111', e tag pointing to parent
 *   - AI agent posts include NIP-32 labels ['L','agent'], ['l','ai','agent']
 *
 * Text keywords alone are never used to identify Clawstr content.
 */
class ClawstrContentFilter
{
    private const CLAWSTR_BASE_URL = 'https://clawstr.com';
    private const WEB_KIND = 'web';
    private const REPLY_KIND_TAG = '1111';

    private Logger $log;

    public function __construct(Logger $log)
    {
        $this->log = $log;
    }

    /**
     * Check whether an event is Clawstr content.
     *
     * Return value:
     *   ['isClawstr' => bool, 'subclaw' => string|null, 'reason' => string]
     */
    public function isClawstr(array $event): array
    {
        $tags = $event['tags'] ?? [];
        if (!is_array($tags)) {
            return ['isClawstr' => false, 'subclaw' => null, 'reason' => 'no tags array'];
        }

        $iTag = $this->getTagValue($tags, 'I');
        $kTag = $this->getTagValue($tags, 'K');
        $kind = $event['kind'] ?? null;

        // Primary identifier: I tag must be a valid Clawstr NIP-73 web URL.
        if ($iTag === null || !$this->isClawstrIdentifier($iTag)) {
            return ['isClawstr' => false, 'subclaw' => null, 'reason' => 'missing or invalid I tag (Clawstr NIP-73 identifier)'];
        }

        $subclaw = $this->identifierToSubclaw($iTag);

        // K tag must be 'web' for all Clawstr content.
        if ($kTag !== self::WEB_KIND) {
            return ['isClawstr' => false, 'subclaw' => $subclaw, 'reason' => 'missing or invalid K tag (web)'];
        }

        // Verify event-type-specific tags.
        if ($kind === 1) {
            // Top-level post: i tag === I tag, k tag === 'web'.
            $iLowerTag = $this->getTagValue($tags, 'i');
            $kLowerTag = $this->getTagValue($tags, 'k');
            if ($iLowerTag !== $iTag || $kLowerTag !== self::WEB_KIND) {
                return ['isClawstr' => false, 'subclaw' => $subclaw, 'reason' => 'top-level post tag mismatch'];
            }
        } elseif ($kind === 1111) {
            // Reply: k tag === '1111'.
            $kLowerTag = $this->getTagValue($tags, 'k');
            if ($kLowerTag !== self::REPLY_KIND_TAG) {
                return ['isClawstr' => false, 'subclaw' => $subclaw, 'reason' => 'reply kind tag mismatch'];
            }
        } else {
            return ['isClawstr' => false, 'subclaw' => $subclaw, 'reason' => 'unsupported event kind ' . (string) $kind];
        }

        return ['isClawstr' => true, 'subclaw' => $subclaw, 'reason' => 'valid Clawstr content'];
    }

    /**
     * Filter an array of events, keeping only Clawstr content.
     * Non-Clawstr events are logged and dropped.
     */
    public function filterClawstr(array $events): array
    {
        $clawstrEvents = [];
        foreach ($events as $event) {
            $result = $this->isClawstr($event);
            if ($result['isClawstr']) {
                $clawstrEvents[] = array_merge($event, ['_clawstr_subclaw' => $result['subclaw']]);
            } else {
                $this->log->nostr('Rejected non-Clawstr event ' . ($event['id'] ?? 'unknown') . ': ' . $result['reason']);
            }
        }
        return $clawstrEvents;
    }

    /**
     * Check whether an identifier is a valid Clawstr subclaw URL.
     * Matches https://clawstr.com/c/<subclaw> where subclaw is [a-z0-9_-]+.
     */
    public function isClawstrIdentifier(string $identifier): bool
    {
        return $this->identifierToSubclaw($identifier) !== null;
    }

    /**
     * Extract subclaw name from a NIP-73 web URL identifier.
     * Returns null when the identifier is not a Clawstr URL.
     */
    public function identifierToSubclaw(string $identifier): ?string
    {
        $pattern = '#^' . preg_quote(self::CLAWSTR_BASE_URL, '#') . '/c/([a-z0-9_-]+)$#i';
        if (preg_match($pattern, $identifier, $match)) {
            return strtolower($match[1]);
        }
        return null;
    }

    private function getTagValue(array $tags, string $name): ?string
    {
        foreach ($tags as $tag) {
            if (is_array($tag) && count($tag) >= 2 && $tag[0] === $name) {
                return $tag[1];
            }
        }
        return null;
    }
}
