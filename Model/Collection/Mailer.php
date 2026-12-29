<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Collection;

use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Mailer
{
    public function __construct(
        private readonly TransportBuilderFactory $builders,
        private readonly TemplateFactory $templates,
        private readonly StoreManagerInterface $stores,
        private readonly DirectoryList $directories,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * Complete validation and rendering before recording the outbound handoff.
     *
     * @param array<string, mixed> $job
     */
    public function prepare(array $job, string $email, string $mode, string $token, string $terms): callable
    {
        $storeId = (int)$job['store_id'];
        $store = $this->stores->getStore($storeId);
        $params = ['_secure' => true, '_scope_to_url' => true];
        if ($job['kind'] === 'invitation') {
            $templateId = 'kramkit_review_invitation';
            $vars = [
                'review_url' => $store->getUrl('kramkit_reviews/invitation/index', $params) . '#' . $token,
                'opt_out_url' => $store->getUrl('kramkit_reviews/invitation/index', $params + ['optout' => 1]) . '#' . $token,
                'code' => $token,
                'incentive' => $terms,
            ];
        } else {
            $templateId = 'kramkit_question_answer';
            $vars = ['history_url' => $store->getUrl('kramkit_reviews/account/index', $params)];
        }
        $options = ['area' => Area::AREA_FRONTEND, 'store' => $storeId];
        if ($mode === 'mail') {
            if ($this->config->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $storeId)) {
                throw new LocalizedException(__('Magento email delivery is disabled.'));
            }
            $transport = $this->builders->create()->setTemplateIdentifier($templateId)
                ->setTemplateOptions($options)->setTemplateVars($vars)
                ->setFromByScope('general', $storeId)->addTo($email)->getTransport();
            return static fn () => $transport->sendMessage();
        }
        if ($mode !== 'sink') {
            throw new LocalizedException(__('Review mail delivery is off.'));
        }

        $directory = $this->sinkDirectory();
        if ((!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) || is_link($directory)) {
            throw new \RuntimeException('The local review mail sink is unavailable.');
        }
        $template = $this->templates->create()->setId($templateId)->setOptions($options)->setVars($vars);
        $body = $template->processTemplate();
        $record = json_encode([
            'job_id' => (int)$job['job_id'],
            'kind' => $job['kind'],
            'store_id' => $storeId,
            'locale' => $this->config->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId),
            'to' => $email,
            'subject' => $template->getSubject(),
            'html' => $body,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $path = $directory . '/' . (int)$job['job_id'] . '-' . ((int)$job['attempts'] + 1) . '.json';
        return static function () use ($path, $record): void {
            $handle = fopen($path, 'xb');
            if ($handle === false) {
                throw new \RuntimeException('The local review mail sink could not reserve an output file.');
            }
            try {
                if (!chmod($path, 0600) || fwrite($handle, $record) !== strlen($record) || !fflush($handle)) {
                    throw new \RuntimeException('The local review mail sink could not write a complete message.');
                }
            } finally {
                fclose($handle);
            }
        };
    }

    public function sinkDirectory(): string
    {
        return $this->directories->getPath(DirectoryList::VAR_DIR) . '/kramkit-review-mail';
    }

    /** @param int[] $ids */
    public function removeSinkRecords(array $ids): void
    {
        foreach ($ids as $id) {
            foreach (glob($this->sinkDirectory() . '/' . $id . '-*.json') ?: [] as $path) {
                if (!unlink($path)) {
                    throw new \RuntimeException('A local review mail record could not be removed.');
                }
            }
        }
    }
}
