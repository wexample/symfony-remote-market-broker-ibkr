<?php

namespace Wexample\SymfonyRemoteMarketBrokerIbkr\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteMarketBrokerIbkr\Service\IbkrBroker;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('wexample_symfony_remote_market_broker_ibkr');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('url')->defaultValue(IbkrBroker::DEFAULT_URL)->info('Where the Flex Web Service of Interactive Brokers answers.')->end()
                ->scalarNode('flex_token')->defaultValue('%env(default::IBKR_FLEX_TOKEN)%')->info('The Flex Web Service token of the account (Client Portal, Reporting, Flex Queries); empty, the account reads Unconfigured — its fees are read all the same.')->end()
                ->scalarNode('flex_query')->defaultValue('%env(default::IBKR_FLEX_QUERY_ID)%')->info('The id of an Activity Flex Query holding the sections Net Asset Value (NAV) in Base, Open Positions and Trades.')->end()
            ->end()
            ->append(ClientOptionsConfigHelper::createNode());

        return $treeBuilder;
    }
}
