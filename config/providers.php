<?php

use App\Contracts\AdvisoryModelInterface;
use App\Contracts\EmbeddingInterface;
use App\Contracts\ImageDiagnosisInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Contracts\WeatherProviderInterface;
use App\Contracts\WhatsAppGatewayInterface;
use App\Services\Providers\ForecastWeatherProvider;
use App\Services\Providers\RoutedAdvisoryModel;
use App\Services\Providers\UnconfiguredEmbedding;
use App\Services\Providers\UnconfiguredPaymentGateway;
use App\Services\Providers\UnconfiguredWhatsAppGateway;

/*
 * Which class answers for each outside service (ADR-003). Changing vendor is a
 * new class and one line here. SMS is not listed: SmsProviderManager already
 * does this for it, from services.sms.provider.
 */
return [
    'bindings' => [
        AdvisoryModelInterface::class => RoutedAdvisoryModel::class,
        ImageDiagnosisInterface::class => RoutedAdvisoryModel::class,
        EmbeddingInterface::class => UnconfiguredEmbedding::class,
        PaymentGatewayInterface::class => UnconfiguredPaymentGateway::class,
        WhatsAppGatewayInterface::class => UnconfiguredWhatsAppGateway::class,
        WeatherProviderInterface::class => ForecastWeatherProvider::class,
    ],
];
