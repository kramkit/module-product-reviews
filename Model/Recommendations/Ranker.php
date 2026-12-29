<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Recommendations;

/** Rank repeated phrases by distinct review and answer support. */
class Ranker
{
    public const LIMIT = 12;
    private const EXCERPT_LENGTH = 120;
    private const WORD_LIMIT = 50;
    private const SENSITIVE_PATTERNS = [
        '~(?:https?://|ftp://|www\.|mailto:|[\p{L}\p{N}._%+\-]+\s*(?:@|\[at\]|\(at\))\s*'
        . '[\p{L}\p{N}.\-]+|(?<!\p{L})@[\p{L}\p{N}_]+'
        . '|\b[\p{L}\p{N}-]+\.(?:com|org|net|edu|gov|io|co\.uk|test|example|de|fr|es|it|nl|pt)\b)~iu',
        '~(?<!\p{L})\d(?:[ .+()/\-]*\d){6,}(?!\p{L})|\b\d{1,3}(?:\.\d{1,3}){3}\b~u',
        '~\b(?:order|invoice|tracking|account|serial|customer|member|reference|ticket|confirmation|card|passport|tax)'
        . '\s*(?:id|no\.?|number|code)?\s*(?:[:#=]|(?=[\p{L}-]*\d))\s*[\p{L}\p{N}-]+~iu',
        '~\b(?:password|passcode|secret\s+key|api\s+key|e-?mail|phone\s+number|postal\s+address'
        . '|my\s+name\s+is|contact\s+me|i\s+live\s+at|ship\s+to|deliver\s+to'
        . '|contraseña|mot de passe|passwort|wachtwoord|senha|codice fiscale)\b~iu',
        '~\b\d{1,6}\s+(?:[\p{L}’\'-]+\s+){1,4}(?:avenue|ave|blvd|boulevard|drive|lane|road|rd|st|street|way)\b~iu',
    ];

    public function __construct(private readonly Vocabulary $vocabulary)
    {
    }

    /**
     * @param list<array{id: int, kind: string, first: string, second: string}> $sources
     * @param list<array{label: string, term: string}> $configured
     * @return list<array{id: string, label: string, term: string, reviews: int, answers: int,
     *     excerpts: list<array{kind: string, text: string}>, variants: list<string>}>
     */
    public function rank(array $sources, array $configured, string $locale): array
    {
        $language = strtolower(substr($locale, 0, 2));
        $stop = $this->vocabulary->stopWords($language);
        $excluded = [];
        foreach ($configured as $topic) {
            $excluded[$this->vocabulary->key($topic['term'], $language)] = true;
            $excluded[$this->vocabulary->key($topic['label'], $language)] = true;
        }

        $candidates = [];
        $singletons = [];
        foreach ($sources as $source) {
            foreach ([$source['first'], $source['second']] as $field) {
                $safe = $this->safeField($field);
                if ($safe === '') {
                    continue;
                }
                $this->collect($candidates, $singletons, $safe, $source, $language, $stop, $excluded);
            }
        }

        unset($singletons);
        $ranked = [];
        $scores = [];
        foreach ($candidates as $key => $candidate) {
            $reviews = count($candidate['review'] ?? []);
            $answers = count($candidate['answer'] ?? []);
            $forms = $candidate['forms'];
            uasort($forms, static fn (array $a, array $b): int =>
                count($b['sources']) <=> count($a['sources']) ?: strcmp($a['term'], $b['term']));
            $variants = array_column(array_values($forms), 'term');
            $term = array_shift($variants);
            $key = (string)$key;
            $ranked[$key] = [
                'id' => hash('sha256', $key),
                'label' => mb_convert_case(mb_substr($term, 0, 1, 'UTF-8'), MB_CASE_TITLE, 'UTF-8')
                    . mb_substr($term, 1, null, 'UTF-8'),
                'term' => $term,
                'reviews' => $reviews,
                'answers' => $answers,
                'excerpts' => array_values($candidate['excerpts']),
                'variants' => array_slice($variants, 0, 4)
            ];
            $scores[$key] = $this->score($key, $ranked[$key]);
        }
        uksort($ranked, static function (string $a, string $b) use ($scores): int {
            return $scores[$b] <=> $scores[$a]
                ?: substr_count($b, ' ') <=> substr_count($a, ' ')
                ?: strcmp($a, $b);
        });

        return $this->distinctTopics($ranked, $candidates);
    }

    private function score(string $key, array $topic): int
    {
        $support = $topic['reviews'] + $topic['answers'];
        $diversity = min(2, $topic['reviews'], $topic['answers']);
        $specificity = str_contains($key, ' ') ? 2 : 0;
        return 2 * $support + $specificity + $diversity;
    }

    private function safeField(string $field): string
    {
        if ($field === '' || !mb_check_encoding($field, 'UTF-8')) {
            return '';
        }
        $decoded = html_entity_decode($field, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach (self::SENSITIVE_PATTERNS as $pattern) {
            if (preg_match($pattern, $decoded) !== 0) {
                return '';
            }
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $decoded) || $decoded !== $field
            || str_contains($field, '<') || str_contains($field, '>')) {
            return '';
        }
        return $field;
    }

    private function collect(
        array &$candidates,
        array &$singletons,
        string $field,
        array $source,
        string $language,
        array $stop,
        array $excluded
    ): void {
        $previous = null;
        $words = array_slice($this->vocabulary->words($field), 0, self::WORD_LIMIT);
        foreach ($words as [$word, $position]) {
            if (!$this->vocabulary->isCandidate($word, $language, $stop)) {
                $previous = null;
                continue;
            }
            $isDescriptor = $this->vocabulary->isDescriptor($word, $language);
            if (!$isDescriptor) {
                $this->add($candidates, $singletons, $word, $position, $field, $source, $language, $excluded);
            }
            if ($previous !== null && !($isDescriptor && $previous[2])
                && $position === $previous[1] + strlen($previous[0]) + 1 && $field[$position - 1] === ' '
            ) {
                $this->add(
                    $candidates, $singletons, $previous[0] . ' ' . $word, $previous[1], $field, $source, $language, $excluded
                );
            }
            $previous = [$word, $position, $isDescriptor];
        }
    }

    private function add(
        array &$candidates,
        array &$singletons,
        string $term,
        int $position,
        string $field,
        array $source,
        string $language,
        array $excluded
    ): void {
        $key = $this->vocabulary->key($term, $language);
        if (isset($excluded[$key])) {
            return;
        }
        if (!isset($candidates[$key])) {
            // Keep only the first occurrence until a separate source supports the phrase.
            $singletons[$key] ??= [$term, $position, $field, $source['kind'], $source['id']];
            [$firstTerm, $firstPosition, $firstField, $firstKind, $firstId] = $singletons[$key];
            if ($firstKind === $source['kind'] && $firstId === $source['id']) {
                return;
            }
            unset($singletons[$key]);
            $candidates[$key] = [];
            $this->addEvidence($candidates[$key], $firstTerm, $firstPosition, $firstField, $firstKind, $firstId);
        }
        $this->addEvidence($candidates[$key], $term, $position, $field, $source['kind'], $source['id']);
    }

    private function addEvidence(array &$candidate, string $term, int $position, string $field, string $kind, int $id): void
    {
        if (isset($candidate[$kind][$id])) {
            return;
        }
        $candidate[$kind][$id] = true;
        $form = &$candidate['forms'][$this->vocabulary->fold($term)];
        $form['term'] ??= $term;
        $form['sources'][$kind . ':' . $id] = true;
        $candidate['excerpts'][$kind] ??= ['kind' => $kind, 'text' => $this->excerpt($field, $position, $term)];
    }

    private function excerpt(string $field, int $position, string $term): string
    {
        $start = max(0, mb_strlen(substr($field, 0, $position), 'UTF-8') - 26);
        $length = max(self::EXCERPT_LENGTH, mb_strlen($term, 'UTF-8') + 26);
        $excerpt = mb_substr($field, $start, $length, 'UTF-8');
        $excerpt = trim((string)preg_replace('/\s+/u', ' ', $excerpt));
        return ($start > 0 ? '…' : '') . $excerpt . ($start + $length < mb_strlen($field, 'UTF-8') ? '…' : '');
    }

    private function distinctTopics(array $ranked, array $candidates): array
    {
        $topics = [];
        foreach ($ranked as $key => $topic) {
            $key = (string)$key;
            foreach (array_keys($topics) as $other) {
                $other = (string)$other;
                if (str_contains(' ' . $other . ' ', ' ' . $key . ' ')
                    && ($candidates[$key]['review'] ?? []) === ($candidates[$other]['review'] ?? [])
                    && ($candidates[$key]['answer'] ?? []) === ($candidates[$other]['answer'] ?? [])
                ) {
                    continue 2;
                }
            }
            $topics[$key] = $topic;
            if (count($topics) === self::LIMIT) {
                break;
            }
        }
        return array_values($topics);
    }
}
