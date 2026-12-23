<?php

declare(strict_types=1);

namespace Twint\ExpressCheckout\Service;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Twint\Core\Service\SettingServiceInterface;

class ExpressCheckoutButtonService
{
    private static ?array $buttons = null;

    public function __construct(
        private readonly SettingServiceInterface $settingService,
        private readonly ExpressCheckoutAvailability $availability
    ) {
    }

    public static function isEnabled(string $screen): bool
    {
        return is_array(self::$buttons) && in_array($screen, self::$buttons, true);
    }

    public function getButtons(SalesChannelContext $context): array
    {
        if (is_array(self::$buttons)) {
            return self::$buttons;
        }

        /**
         * Get the payment methods for the sales channel. Already filtered by active rules.
         */
        $paymentMethods = $this->availability->getAvailablePaymentMethods($context);
        $context->getSalesChannel()
            ->setPaymentMethods($paymentMethods);

        self::$buttons = $this->availability->isAvailable($context, $paymentMethods)
            ? $this->settingService->getSetting($context->getSalesChannel()->getId())
                ->getScreens()
            : [];

        return self::$buttons;
    }
}
