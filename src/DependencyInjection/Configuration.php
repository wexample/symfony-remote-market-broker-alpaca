<?php

namespace Wexample\SymfonyRemoteMarketBrokerAlpaca\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Wexample\SymfonyRemoteMarketBrokerAlpaca\Service\AlpacaBroker;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('wexample_symfony_remote_market_broker_alpaca');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('url')->defaultValue(AlpacaBroker::DEFAULT_URL)->info('Where the trading API of Alpaca answers: https://paper-api.alpaca.markets for a paper account, whose key the live address refuses.')->end()
                ->scalarNode('api_key')->defaultValue('%env(default::ALPACA_KEY)%')->info('The key id; empty, the broker reads Unconfigured.')->end()
                ->scalarNode('api_secret')->defaultValue('%env(default::ALPACA_SECRET)%')->info('Its secret.')->end()
            ->end();

        return $treeBuilder;
    }
}
