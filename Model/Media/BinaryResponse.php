<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Media;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;

class BinaryResponse
{
    public function __construct(
        private readonly RawFactory $results,
        private readonly Http $request
    ) {
    }

    public function serve(?array $row, bool $track = false): Raw
    {
        $result = $this->results->create()
            ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setHeader('Cross-Origin-Resource-Policy', 'same-origin', true)
            ->setHeader('X-Robots-Tag', 'noindex', true);
        if (!$row || !is_string($row['content']) || $row['content'] === '' || ($track && $row['kind'] !== 'video')) {
            return $result->setHttpResponseCode(404)
                ->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
                ->setContents('');
        }

        $content = $row['content'];
        $video = $row['kind'] === 'video' && !$track;
        $mime = $track ? 'text/vtt; charset=UTF-8' : ($video ? 'video/mp4' : 'image/jpeg');
        $result->setHeader('Content-Type', $mime, true)->setHeader('Content-Disposition', 'inline', true);
        $range = $this->request->getHeader('Range');
        if ($video) {
            $result->setHeader('Accept-Ranges', 'bytes', true);
        }
        if ($video && is_string($range) && !$this->request->getHeader('If-Range') && !$this->request->isHead()) {
            $length = strlen($content);
            $slice = $this->range($range, $length);
            if ($slice === null) {
                return $result->setHttpResponseCode(416)
                    ->setHeader('Content-Range', 'bytes */' . $length, true)->setContents('');
            }
            [$first, $last] = $slice;
            $result->setHttpResponseCode(206)
                ->setHeader('Content-Range', "bytes {$first}-{$last}/{$length}", true);
            $content = substr($content, $first, $last - $first + 1);
        }
        return $result->setHeader('Content-Length', (string)strlen($content), true)
            ->setContents($this->request->isHead() ? '' : $content);
    }

    private function range(string $range, int $length): ?array
    {
        if (!preg_match('/^bytes=(\d{0,19})-(\d{0,19})$/D', $range, $parts) || $parts[1] . $parts[2] === '') {
            return null;
        }
        if ($parts[1] === '') {
            return (int)$parts[2] > 0 ? [max(0, $length - (int)$parts[2]), $length - 1] : null;
        }
        $first = (int)$parts[1];
        $last = $parts[2] === '' ? $length - 1 : min($length - 1, (int)$parts[2]);
        return $first <= $last ? [$first, $last] : null;
    }
}
