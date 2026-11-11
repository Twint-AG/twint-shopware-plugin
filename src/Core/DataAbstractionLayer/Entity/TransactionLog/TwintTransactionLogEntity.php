<?php

declare(strict_types=1);

namespace Twint\Core\DataAbstractionLayer\Entity\TransactionLog;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;

class TwintTransactionLogEntity extends Entity
{
    use EntityIdTrait;

    protected ?OrderEntity $order = null;

    protected ?StateMachineStateEntity $paymentState = null;

    protected ?StateMachineStateEntity $orderState = null;

    /**
     * Association names as declared in TwintTransactionLogDefinition (and used by
     * the administration): the DAL hydrates these, not $paymentState / $orderState.
     */
    protected ?StateMachineStateEntity $paymentStateMachineState = null;

    protected ?StateMachineStateEntity $orderStateMachineState = null;

    protected ?string $orderId;

    protected ?string $orderVersionId = null;

    protected ?string $paymentStateId;

    protected ?string $orderStateId;

    protected ?string $transactionId;

    protected ?string $pairingId;

    protected string $apiMethod;

    protected array $soapAction;

    protected string $request;

    protected string $response;

    protected array $soapRequest;

    protected array $soapResponse;

    protected ?string $exception;

    public function getOrder(): ?OrderEntity
    {
        return $this->order;
    }

    public function getOrderId(): ?string
    {
        return $this->orderId;
    }

    public function getPaymentStateId(): ?string
    {
        return $this->paymentStateId;
    }

    public function getPaymentState(): ?StateMachineStateEntity
    {
        return $this->paymentStateMachineState ?? $this->paymentState;
    }

    public function getOrderStateId(): ?string
    {
        return $this->orderStateId;
    }

    public function getOrderState(): ?StateMachineStateEntity
    {
        return $this->orderStateMachineState ?? $this->orderState;
    }

    public function getTransactionId(): ?string
    {
        return $this->transactionId;
    }

    public function getPairingId(): ?string
    {
        return $this->pairingId;
    }

    public function getApiMethod(): string
    {
        return $this->apiMethod;
    }

    public function getRequest(): string
    {
        return $this->request;
    }

    public function getResponse(): string
    {
        return $this->response;
    }

    public function getSoapRequest(): array
    {
        return $this->soapRequest;
    }

    public function getSoapResponse(): array
    {
        return $this->soapResponse;
    }

    public function getException(): ?string
    {
        return $this->exception;
    }
}
