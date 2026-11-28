<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Search Execution Mode Enum.
 *
 * Defines query parsing and matching strategies for global search operations.
 *
 * @package App\Core\Search\Domain\Model
 */
enum SearchMode: string
{
    case SMART        = 'smart';
    case WORDS_AND    = 'words_and';
    case WORDS_OR     = 'words_or';
    case EXACT_PHRASE = 'exact_phrase';
    case PARTIAL      = 'partial';

    /**
     * Returns human-readable label.
     *
     * @return string Mode display label.
     */
    public function label(): string
    {
        return match ($this) {
            self::SMART        => 'Smart (Advanced)',
            self::WORDS_AND    => 'All words (AND)',
            self::WORDS_OR     => 'Any word (OR)',
            self::EXACT_PHRASE => 'Exact phrase ("...")',
            self::PARTIAL      => 'Partial word (Prefix/Wildcard)',
        };
    }
}
