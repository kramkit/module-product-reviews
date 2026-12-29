<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

/** Extract a small set of distinct words from a shopper's question. */
class QuestionTerms
{
    private const COMMON = [
        'and', 'are', 'can', 'could', 'does', 'for', 'from', 'has', 'have', 'how', 'into', 'its', 'may',
        'please', 'the', 'there', 'these', 'they', 'this', 'that', 'what', 'when', 'where', 'which', 'will',
        'with', 'would', 'you', 'your'
    ];

    public function extract(string $question): array
    {
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($question), -1, PREG_SPLIT_NO_EMPTY);
        $terms = [];
        foreach ($words ?: [] as $word) {
            $length = mb_strlen($word);
            if ($length < 2 || $length > 48 || in_array($word, self::COMMON, true)
                || ($length === 2 && preg_match('/^[a-z]{2}$/D', $word))
                || !preg_match('/\p{L}/u', $word)
            ) {
                continue;
            }
            $terms[$word] = $word;
            if (count($terms) === 8) {
                break;
            }
        }
        return array_values($terms);
    }
}
