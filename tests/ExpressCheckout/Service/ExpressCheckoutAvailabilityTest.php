<?php

declare(strict_types=1);

namespace Twint\Tests\ExpressCheckout\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRouteResponse;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Country\SalesChannel\AbstractCountryRoute;
use Shopware\Core\System\Country\SalesChannel\CountryRouteResponse;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\HttpFoundation\Request;
use Twint\Core\Model\TwintSettingStruct;
use Twint\Core\Service\SettingServiceInterface;
use Twint\ExpressCheckout\Service\ExpressCheckoutAvailability;
use Twint\ExpressCheckout\Util\PaymentMethodUtil;

/**
 * @internal
 */
class ExpressCheckoutAvailabilityTest extends TestCase
{
    private const EXPRESS_METHOD = '019fdb4f7e00728089d982664e3708e2';

    public function testAvailableWhenEveryConditionHolds(): void
    {
        self::assertTrue($this->isAvailable());
    }

    public function testNotAvailableWhenCredentialsAreNotValidated(): void
    {
        self::assertFalse($this->isAvailable(validated: false));
    }

    public function testNotAvailableWhenTheExpressMethodIsNotAmongTheAvailableMethods(): void
    {
        self::assertFalse($this->isAvailable(methodAvailable: false));
    }

    public function testNotAvailableForAnotherCurrency(): void
    {
        self::assertFalse($this->isAvailable(currency: 'EUR'));
    }

    public function testNotAvailableWithoutTheAllowedCountry(): void
    {
        self::assertFalse($this->isAvailable(country: 'DE'));
    }

    public function testNotAvailableForACustomerGroupThatDisplaysNetPrices(): void
    {
        self::assertFalse($this->isAvailable(displayGross: false));
    }

    public function testWithoutACollectionOnlyTheMethodsAvailableAtCheckoutCount(): void
    {
        $method = new PaymentMethodEntity();
        $method->setId(self::EXPRESS_METHOD);
        $response = $this->createMock(PaymentMethodRouteResponse::class);
        $response->method('getPaymentMethods')
            ->willReturn(new PaymentMethodCollection([$method]));

        $route = $this->createMock(AbstractPaymentMethodRoute::class);
        // The same filter the checkout uses: methods blocked by a rule are left out.
        $route->expects(self::once())
            ->method('load')
            ->with(self::callback(
                static fn (Request $request): bool => $request->query->get('onlyAvailable') === '1'
            ))
            ->willReturn($response);

        self::assertTrue($this->isAvailable(route: $route));
    }

    public function testNotAvailableWithoutACollectionWhenCheckoutDoesNotOfferTheExpressMethod(): void
    {
        $response = $this->createMock(PaymentMethodRouteResponse::class);
        $response->method('getPaymentMethods')
            ->willReturn(new PaymentMethodCollection());
        $route = $this->createMock(AbstractPaymentMethodRoute::class);
        $route->method('load')
            ->willReturn($response);

        self::assertFalse($this->isAvailable(route: $route));
    }

    private function isAvailable(
        bool $validated = true,
        bool $methodAvailable = true,
        string $currency = 'CHF',
        string $country = 'CH',
        bool $displayGross = true,
        ?AbstractPaymentMethodRoute $route = null
    ): bool {
        $methods = new PaymentMethodCollection();
        if ($methodAvailable) {
            $method = new PaymentMethodEntity();
            $method->setId(self::EXPRESS_METHOD);
            $methods->add($method);
        }

        $util = $this->createMock(PaymentMethodUtil::class);
        $util->method('getExpressCheckoutMethodId')
            ->willReturn(self::EXPRESS_METHOD);
        $util->method('isExpressCheckoutEnabled')
            ->willReturnCallback(
                static fn ($context, ?PaymentMethodCollection $given = null): bool => $given !== null && $given->has(self::EXPRESS_METHOD)
            );

        $setting = $this->createMock(TwintSettingStruct::class);
        $setting->method('getValidated')
            ->willReturn($validated);
        $settings = $this->createMock(SettingServiceInterface::class);
        $settings->method('getSetting')
            ->willReturn($setting);

        $countryEntity = new CountryEntity();
        $countryEntity->setId('019fdb4e653373b8a1b499d3d13a9275');
        $countryEntity->setIso($country);
        $countryResponse = $this->createMock(CountryRouteResponse::class);
        $countryResponse->method('getCountries')
            ->willReturn(new CountryCollection([$countryEntity]));
        $countries = $this->createMock(AbstractCountryRoute::class);
        $countries->method('load')
            ->willReturn($countryResponse);

        $channel = new SalesChannelEntity();
        $channel->setId('019fdb4ea191735d95da829c343bc779');
        $currencyEntity = new CurrencyEntity();
        $currencyEntity->setIsoCode($currency);
        $group = new CustomerGroupEntity();
        $group->setDisplayGross($displayGross);

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannel')
            ->willReturn($channel);
        $context->method('getCurrency')
            ->willReturn($currencyEntity);
        $context->method('getCurrentCustomerGroup')
            ->willReturn($group);

        $availability = new ExpressCheckoutAvailability(
            $util,
            $settings,
            $route ?? $this->createMock(AbstractPaymentMethodRoute::class),
            $countries
        );

        // With a route the caller passes no collection, so the service loads the methods itself.
        return $route instanceof AbstractPaymentMethodRoute
            ? $availability->isAvailable($context)
            : $availability->isAvailable($context, $methods);
    }
}
