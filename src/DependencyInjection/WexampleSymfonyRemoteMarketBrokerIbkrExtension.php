<?php

namespace Wexample\SymfonyRemoteMarketBrokerIbkr\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyHelpers\DependencyInjection\AbstractWexampleSymfonyExtension;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteMarketBrokerIbkr\Service\IbkrBroker;

class WexampleSymfonyRemoteMarketBrokerIbkrExtension extends AbstractWexampleSymfonyExtension
{
    public function load(
        array $configs,
        ContainerBuilder $container
    ): void {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('wexample_symfony_remote_market_broker_ibkr.url', $config['url']);
        $container->setParameter('wexample_symfony_remote_market_broker_ibkr.flex_token', $config['flex_token']);
        $container->setParameter('wexample_symfony_remote_market_broker_ibkr.flex_query', $config['flex_query']);

        $this->loadConfig(
            __DIR__,
            $container
        );

        $container->getDefinition(IbkrBroker::class)
            ->setArgument('$options', ClientOptionsConfigHelper::createDefinition($config['options']));
    }
}
