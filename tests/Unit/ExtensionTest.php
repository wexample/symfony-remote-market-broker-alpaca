<?php

namespace Wexample\SymfonyRemoteMarketBrokerAlpaca\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyRemoteMarketBrokerAlpaca\DependencyInjection\WexampleSymfonyRemoteMarketBrokerAlpacaExtension;
use Wexample\SymfonyRemoteMarketBrokerAlpaca\Service\AlpacaBroker;

class ExtensionTest extends TestCase
{
    private const array VARIABLES = ['ALPACA_API_URL', 'ALPACA_KEY'];

    /** @var array<string, string|false> what the machine holds, given back after the test */
    private array $held = [];

    protected function setUp(): void
    {
        // The machine's own variables must neither answer nor be shown by a failing test.
        foreach (self::VARIABLES as $name) {
            $this->held[$name] = getenv($name);
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            false === $this->held[$name] ? putenv($name) : putenv($name.'='.$this->held[$name]);
        }
    }

    public function testTheAddressAndTheKeyComeFromTheEnvironment(): void
    {
        $_ENV['ALPACA_API_URL'] = 'https://paper-api.alpaca.markets';
        $_ENV['ALPACA_KEY'] = 'from-env';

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
