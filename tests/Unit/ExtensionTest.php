<?php

namespace Wexample\SymfonyRemoteMarketBrokerAlpaca\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyRemoteMarketBrokerAlpaca\DependencyInjection\WexampleSymfonyRemoteMarketBrokerAlpacaExtension;
use Wexample\SymfonyRemoteMarketBrokerAlpaca\Service\AlpacaBroker;

class ExtensionTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['ALPACA_API_URL'], $_SERVER['ALPACA_KEY']);
    }

    public function testTheAddressAndTheKeyComeFromTheEnvironment(): void
    {
        $_SERVER['ALPACA_API_URL'] = 'https://paper-api.alpaca.markets';
        $_SERVER['ALPACA_KEY'] = 'from-env';

        $broker = $this->built();

        $this->assertSame('https://paper-api.alpaca.markets', $this->read($broker, 'url'));
        $this->assertSame('from-env', $this->read($broker, 'apiKey'));
    }

    public function testWithoutItsVariableTheAddressIsTheDefaultOne(): void
    {
        $this->assertSame(AlpacaBroker::DEFAULT_URL, $this->read($this->built(), 'url'));
    }

    private function built(): AlpacaBroker
    {
        $container = new ContainerBuilder();
        (new WexampleSymfonyRemoteMarketBrokerAlpacaExtension())->load([], $container);
        $container->getDefinition(AlpacaBroker::class)->setPublic(true);
        $container->compile(true);

        return $container->get(AlpacaBroker::class);
    }

    private function read(object $broker, string $property): mixed
    {
        return (new \ReflectionProperty($broker, $property))->getValue($broker);
    }
}
