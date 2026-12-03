<?php

declare(strict_types=1);

namespace Twint\ExpressCheckout\Service;

use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Country\SalesChannel\AbstractCountryRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Twint\Core\Service\SettingServiceInterface;
use Twint\Core\Setting\Settings;
use Twint\ExpressCheckout\Util\PaymentMethodUtil;

/**
 * Whether Express Checkout can be used in a sales-channel context: the conditions of the Express
 * button without the "which screens" setting. Used by the button and by the express-checkout
 * route, so the route cannot do what the button would not offer.
 */
class ExpressCheckoutAvailability
{
    public function __construct(
        private readonly PaymentMethodUtil $paymentMethodUtil,
        private readonly SettingServiceInterface $settingService,
        private readonly AbstractPaymentMethodRoute $paymentMethodRoute,
        private readonly AbstractCountryRoute $countryRoute
    ) {
    }

    /**
     * The payment methods of the sales channel, already filtered by their availability rules.
     */
    public function getAvailablePaymentMethods(SalesChannelContext $context): PaymentMethodCollection
    {
        $request = new Request();
        $request->query->set('onlyAvailable', '1');

        return $this->paymentMethodRoute->load($request, $context, new Criteria())
            ->getPaymentMethods();
    }

    public function isAvailable(SalesChannelContext $context, ?PaymentMethodCollection $paymentMethods = null): bool
    {
        $paymentMethods ??= $this->getAvailablePaymentMethods($context);

        $settings = $this->settingService->getSetting($context->getSalesChannel()->getId());
        if (!$settings->getValidated()) {
            return false;
        }

        $expressCheckoutMethodId = $this->paymentMethodUtil->getExpressCheckoutMethodId();
        if (!in_array($expressCheckoutMethodId, $paymentMethods->getIds(), true)) {
            return false;
        }

        if (!$this->paymentMethodUtil->isExpressCheckoutEnabled($context, $paymentMethods)) {
            return false;
        }

        if ($context->getCurrency()->getIsoCode() !== Settings::ALLOWED_CURRENCY) {
            return false;
        }

        if (!$this->matchAllowedCountry($context)) {
            return false;
        }

        return $context->getCurrentCustomerGroup()
            ->getDisplayGross();
    }

    private function matchAllowedCountry(SalesChannelContext $context): bool
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('active', true))
            ->addAssociation('states');

        $countries = $this->countryRoute->load(new Request(), $criteria, $context)
            ->getCountries();

        /** @var CountryEntity $country */
        foreach ($countries as $country) {
            if ($country->getIso() === Settings::ALLOWED_COUNTRY) {
                return true;
            }
        }

        return false;
    }
}
