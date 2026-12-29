<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Normalize public plain text before validating, storing or comparing it.
 */
class Text
{
    public const QUESTION_LIMIT = 600;
    public const ANSWER_LIMIT = 2000;
    public const SEARCH_LIMIT = 100;

    /**
     * Validate a new shopper question.
     *
     * @param string $input
     */
    public function question(string $input): string
    {
        $question = $this->normalize($input);
        if (mb_strlen($question) < 5 || mb_strlen($question) > self::QUESTION_LIMIT) {
            throw new LocalizedException(__('Enter a question between 5 and %1 characters.', self::QUESTION_LIMIT));
        }

        return $question;
    }

    /**
     * Require a complete, public answer before publication.
     *
     * @param string $input
     */
    public function answer(string $input): string
    {
        $answer = $this->normalize($input);
        if ($answer === '' || mb_strlen($answer) > self::ANSWER_LIMIT) {
            throw new LocalizedException(__('Enter an answer of up to %1 characters.', self::ANSWER_LIMIT));
        }

        return $answer;
    }

    /**
     * Treat a blank phrase as a request to browse.
     *
     * @param string $input
     */
    public function search(string $input): string
    {
        $term = $this->normalize($input);
        if (mb_strlen($term) > self::SEARCH_LIMIT) {
            throw new LocalizedException(__('Search for up to %1 characters.', self::SEARCH_LIMIT));
        }

        return $term;
    }

    /**
     * Escape literal SQL LIKE characters for queries using ESCAPE '!'.
     *
     * @param string $phrase
     */
    public function contains(string $phrase): string
    {
        return '%' . strtr($phrase, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    /**
     * Keep international text and punctuation, and collapse whitespace to a single space.
     *
     * @param string $text
     */
    private function normalize(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $text)) {
            throw new LocalizedException(__('Please enter valid text.'));
        }

        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }
}
