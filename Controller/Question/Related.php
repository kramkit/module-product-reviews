<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Controller\Question;

use KramKit\ProductReviews\Model\RelatedAnswers;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class Related implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Validator $formKey,
        private readonly RelatedAnswers $related,
        private readonly JsonFactory $json
    ) {
    }

    public function execute(): Json
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'private, no-store', true);
        $draft = $this->request->getPostValue('question');
        $variant = filter_var(
            $this->request->getPostValue('variant', 0),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        );
        if (!is_string($this->request->getParam('form_key')) || !$this->formKey->validate($this->request)
            || !is_string($draft) || $variant === false || $this->request->getPostValue('is_private')
        ) {
            return $result->setHttpResponseCode(400)->setData(['answers' => []]);
        }
        try {
            $answers = $this->related->find($this->request->getPostValue('product_id'), $variant, $draft);
            return $result->setData(['answers' => $answers]);
        } catch (NoSuchEntityException) {
            return $result->setHttpResponseCode(404)->setData(['answers' => []]);
        } catch (LocalizedException) {
            return $result->setHttpResponseCode(400)->setData(['answers' => []]);
        }
    }
}
