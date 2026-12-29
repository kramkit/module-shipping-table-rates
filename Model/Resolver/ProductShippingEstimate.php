<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Resolver;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\ProductEstimate;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;

class ProductShippingEstimate implements ResolverInterface
{
    /**
     * Initialize the shared estimate service.
     *
     * @param ProductEstimate $estimate
     */
    public function __construct(private readonly ProductEstimate $estimate)
    {
    }

    /**
     * @inheritdoc
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): array
    {
        if (!$context instanceof ContextInterface
            || !in_array($context->getUserType(), [
                UserContextInterface::USER_TYPE_GUEST,
                UserContextInterface::USER_TYPE_CUSTOMER,
            ], true)
        ) {
            throw new GraphQlAuthorizationException(__('This estimate is available to storefront shoppers.'));
        }
        $customerId = 0;
        if ($context->getUserType() === UserContextInterface::USER_TYPE_CUSTOMER) {
            $customerId = (int)$context->getUserId();
            if ($customerId <= 0) {
                throw new GraphQlAuthorizationException(__('Sign in again to get a shipping estimate.'));
            }
        }

        $input = $args['input'];
        try {
            $attributes = $this->indexedSelections($input['variant'] ?? [], ['value_id']);
            $options = $this->indexedSelections($input['options'] ?? [], ['text', 'value_id', 'value_ids', 'date']);
            return $this->estimate->estimateForCustomer(
                $input['product_id'],
                $input['qty'],
                $input['country'],
                $input['region'] ?? '',
                $input['postcode'] ?? '',
                $attributes,
                $options,
                $customerId
            );
        } catch (InvalidArgumentException | LocalizedException) {
            throw new GraphQlInputException(__('Check the selected product options, quantity and destination.'));
        }
    }

    /**
     * Turn typed option inputs into the same map used by the product form.
     *
     * @param array $selections
     * @param array $fields
     * @return array
     */
    private function indexedSelections(array $selections, array $fields): array
    {
        if (count($selections) > 100) {
            throw new InvalidArgumentException();
        }

        $indexed = [];
        $valueFields = array_fill_keys($fields, true);
        foreach ($selections as $selection) {
            $id = $selection['id'];
            $values = array_filter(
                array_intersect_key($selection, $valueFields),
                static fn (mixed $value): bool => $value !== null
            );
            if ($id <= 0 || isset($indexed[$id]) || count($values) !== 1) {
                throw new InvalidArgumentException();
            }
            $indexed[$id] = reset($values);
        }
        return $indexed;
    }
}
