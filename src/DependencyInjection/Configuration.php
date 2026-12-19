<?php

namespace Wexample\SymfonyRemoteMarketBrokerAlpaca\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('wexample_symfony_remote_market_broker_alpaca');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('url')->defaultValue('%env(default:wexample_symfony_remote_market_broker_alpaca.default_url:ALPACA_API_URL)%')->info('Where the trading API of Alpaca answers, default the ALPACA_API_URL environment variable, else https://api.alpaca.markets, the live account: https://paper-api.alpaca.markets for a paper one, whose key the live address refuses.')->end()
                ->scalarNode('api_key')->defaultValue('%env(default::ALPACA_KEY)%')->info('The key id; empty, the broker reads Unconfigured.')->end()
                ->scalarNode('api_secret')->defaultValue('%env(default::ALPACA_SECRET)%')->info('Its secret.')->end()
            ->end()
            ->append(ClientOptionsConfigHelper::createNode());

        return $treeBuilder;
    }
}
