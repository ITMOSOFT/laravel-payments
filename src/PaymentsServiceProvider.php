<?php

namespace ItmoSoft\Payments;

use Illuminate\Support\ServiceProvider;
use ItmoSoft\Payments\Contracts\WebhookSignatureVerifier;
use ItmoSoft\Payments\Contracts\PaymentGatewayResolver;
use ItmoSoft\Payments\Services\GatewayHttpClient;
use ItmoSoft\Payments\Services\HmacSha256WebhookVerifier;
use ItmoSoft\Payments\Services\PayFastSignature;
use ItmoSoft\Payments\Services\PaymentGatewayManager;
use ItmoSoft\Payments\Services\PaymentManager;
use ItmoSoft\Payments\Services\StripeWebhookSignatureVerifier;
use ItmoSoft\Payments\Services\SafepayWebhookVerifier;

class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/payments.php', 'itmosoft-payments');
        $this->app->singleton(PaymentManager::class);
        $this->app->alias(PaymentManager::class, 'itmosoft.payments');
        $this->app->singleton(PaymentGatewayManager::class, fn ($app) => new PaymentGatewayManager($app, $app['config']));
        $this->app->bind(PaymentGatewayResolver::class, fn ($app) => $app->make(PaymentGatewayManager::class));
        $this->app->alias(PaymentGatewayManager::class, 'itmosoft.payments.gateways');
        $this->app->singleton(GatewayHttpClient::class);
        $this->app->singleton(WebhookSignatureVerifier::class, HmacSha256WebhookVerifier::class);
        $this->app->singleton(SafepayWebhookVerifier::class);
        $this->app->singleton(PayFastSignature::class);
        $this->app->singleton(StripeWebhookSignatureVerifier::class, fn ($app) => new StripeWebhookSignatureVerifier((int) $app['config']->get('itmosoft-payments.gateways.stripe.webhook_tolerance', 300)));
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/payments.php' => config_path('itmosoft-payments.php')], 'itmosoft-payments-config');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
