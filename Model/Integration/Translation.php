<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Integration;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\Text;
use Magento\Store\Api\Data\StoreInterface;

class Translation
{
    private const REQUEST = 'kramkit-review-translation-request-v1';
    private const DECISION = 'kramkit-review-translation-decision-v1';

    public function __construct(
        private readonly Policy $policy,
        private readonly PublicContent $content,
        private readonly Files $files,
        private readonly Text $text
    ) {
    }

    public function request(string $code, string $provider, int $id, string $target, string $output): array
    {
        $store = $this->policy->store($code);
        $this->policy->assertOptIn($store, 'translation', $provider);
        $record = $this->requestData($store, $provider, $id, $target);
        return $this->files->write($output, function ($handle) use ($record): array {
            $this->files->line($handle, $record);
            return ['requested' => 1, 'source_revision' => $record['source']['revision']];
        });
    }

    public function review(
        string $code,
        string $provider,
        string $requestFile,
        string $suggestionFile,
        string $decision,
        int $actor,
        string $output
    ): array {
        if (!in_array($decision, ['approved', 'declined'], true)) {
            throw new InvalidArgumentException('Choose approved or declined for the translation decision.');
        }
        $store = $this->policy->store($code);
        $this->policy->assertOptIn($store, 'translation', $provider);
        $this->policy->assertApprover($actor, $store);
        $request = $this->files->document($requestFile);
        $id = $request['source']['question_id'] ?? null;
        $target = $request['target_locale'] ?? null;
        if (($request['format'] ?? null) !== self::REQUEST || ($request['provider'] ?? null) !== $provider
            || ($request['store'] ?? null) !== $code || ($request['store_id'] ?? null) !== (int)$store->getId()
            || !is_int($id) || $id < 1 || !is_string($target)
        ) {
            throw new InvalidArgumentException('Use the original translation request for this store view and provider.');
        }

        $current = $this->requestData($store, $provider, $id, $target);
        if (($request['source_digest'] ?? null) !== $current['source_digest'] || ($request['source'] ?? null) !== $current['source']) {
            throw new InvalidArgumentException('The public source answer changed. Prepare a new translation request.');
        }
        $suggestion = $this->files->document($suggestionFile);
        if (($suggestion['source_digest'] ?? null) !== $current['source_digest'] || ($suggestion['target_locale'] ?? null) !== $target
            || !is_string($suggestion['question'] ?? null) || !is_string($suggestion['answer'] ?? null)
        ) {
            throw new InvalidArgumentException('The suggestion must reference the source digest and target locale from the request.');
        }
        if (mb_strlen($suggestion['question']) > Text::QUESTION_LIMIT || mb_strlen($suggestion['answer']) > Text::ANSWER_LIMIT) {
            throw new InvalidArgumentException('The translated question or answer exceeds the storefront text limit.');
        }
        $this->text->question($suggestion['question']);
        $this->text->answer($suggestion['answer']);
        $translated = ['question' => $suggestion['question'], 'answer' => $suggestion['answer']];
        $record = [
            'format' => self::DECISION, 'store' => $code, 'store_id' => (int)$store->getId(), 'provider' => $provider,
            'target_locale' => $target, 'decision' => $decision, 'reviewer_id' => $actor,
            'question_id' => $id, 'product_id' => $current['source']['product_id'],
            'source_revision' => $current['source']['revision'], 'source_digest' => $current['source_digest'],
            'suggestion_digest' => $this->digest($translated), 'decided_at' => gmdate('Y-m-d\TH:i:s\Z')
        ];
        if ($decision === 'approved') {
            $record['translation'] = $translated;
        }

        return $this->files->write($output, function ($handle) use ($record, $decision): array {
            $this->files->line($handle, $record);
            return ['decision' => $decision, 'source_revision' => $record['source_revision']];
        });
    }

    private function requestData(StoreInterface $store, string $provider, int $id, string $target): array
    {
        if (!preg_match('/\A[a-z]{2,3}(?:_[A-Z][a-z]{3})?_(?:[A-Z]{2}|[0-9]{3})\z/D', $target)) {
            throw new InvalidArgumentException('Provide a target Magento locale such as de_DE or fr_CA.');
        }
        $source = $this->content->answer($store, $id);
        if ($source['locale'] === $target) {
            throw new InvalidArgumentException('Choose a target locale different from the source locale.');
        }
        return [
            'format' => self::REQUEST, 'store' => $store->getCode(), 'store_id' => (int)$store->getId(),
            'provider' => $provider, 'target_locale' => $target, 'source' => $source,
            'source_digest' => $this->digest([
                'store_id' => (int)$store->getId(), 'provider' => $provider, 'target_locale' => $target, 'source' => $source
            ])
        ];
    }

    private function digest(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
