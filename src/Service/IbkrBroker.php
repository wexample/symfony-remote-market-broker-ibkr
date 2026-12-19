<?php

namespace Wexample\SymfonyRemoteMarketBrokerIbkr\Service;

use DateTimeImmutable;
use DateTimeInterface;
use SimpleXMLElement;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\SymfonyRemoteMarketBroker\Class\AbstractHttpBroker;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountFill;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountPosition;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerFees;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBroker\Interface\AccountBalanceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\BalanceHistoryReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FeeReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FillReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PositionReaderInterface;

/**
 * An Interactive Brokers account, read from a Flex query — the one way to read
 * an account over plain HTTP, with a token that can do nothing else: its
 * gateway speaks a protocol of its own, kept by the trader.
 *
 * A Flex statement is the account as of the last close, not now: its worth
 * day after day in its base currency (`Net Asset Value (NAV) in Base`), its
 * open positions, its trades over the period the query was saved with. One
 * statement answers every reading; it is asked for, then fetched once ready,
 * and kept until the service is reset — Interactive Brokers allows few
 * requests a minute.
 *
 * Its fees are its published ones, tiered pricing, in US dollars: its API
 * does not say them. Its prices cannot be read from here: an app gives its
 * own under the broker's name (`PriceReaderInterface`) for its paper account.
 */
class IbkrBroker extends AbstractHttpBroker implements AccountBalanceReaderInterface, BalanceHistoryReaderInterface, PositionReaderInterface, FillReaderInterface, FeeReaderInterface, ResetInterface
{
    public const string NAME = 'ibkr';

    public const string KEY = 'market_broker_ibkr';

    public const string DEFAULT_URL = 'https://ndcdyn.interactivebrokers.com/AccountManagement/FlexWebService';

    /** Flex Web Service, version 3. */
    private const int VERSION = 3;

    /** The statement is not ready yet: asked again a little later. */
    private const string IN_PROGRESS = '1019';

    private const int FETCH_ATTEMPTS = 6;

    private ?SimpleXMLElement $statement = null;

    public function __construct(
        HttpClientInterface $httpClient,
        private readonly string $url = self::DEFAULT_URL,
        private readonly ?string $flexToken = null,
        private readonly ?string $flexQuery = null,
        private readonly float $fetchPause = 2.0,
        ClientOptions $options = new ClientOptions(),
    ) {
        parent::__construct($httpClient, $options);
    }

    public function reset(): void
    {
        $this->statement = null;
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return 'Interactive Brokers account';
    }

    protected function getUnconfiguredReason(): ?string
    {
        return '' === (string) $this->flexToken || '' === (string) $this->flexQuery ? 'No Flex token or query id: fees only.' : null;
    }

    /**
     * The token is part of every address the statement is asked at.
     */
    protected function getSecrets(): array
    {
        return [$this->flexToken];
    }

    protected function getTitle(): string
    {
        return 'Interactive Brokers';
    }

    protected function probe(): RemoteStatus
    {
        $this->statement();

        return RemoteStatus::up('As of the last close: a Flex statement is not live.');
    }

    public function readBalance(): AccountBalance
    {
        $history = [...$this->readBalanceHistory(new DateTimeImmutable('@0'))];

        return end($history) ?: throw new BrokerException('The Flex query holds no Net Asset Value: add the section "Net Asset Value (NAV) in Base".');
    }

    public function readBalanceHistory(DateTimeInterface $from): iterable
    {
        $statement = $this->statement();
        $currency = (string) ($statement->xpath('//AccountInformation/@currency')[0] ?? 'USD');
        $points = [];
        foreach ($statement->xpath('//EquitySummaryByReportDateInBase') as $day) {
            $date = self::dateOf((string) $day['reportDate']);
            if (null !== $date && $date >= $from && '' !== (string) $day['total']) {
                // The worth at that day's close.
                $points[] = new AccountBalance((string) $day['total'], (string) ($day['currency'] ?: $currency), ((string) $day['cash']) ?: null, $date->setTime(23, 59, 59));
            }
        }
        usort($points, static fn (AccountBalance $first, AccountBalance $second): int => $first->readAt <=> $second->readAt);

        return $points;
    }

    public function readPositions(): iterable
    {
        $positions = [];
        foreach ($this->statement()->xpath('//OpenPositions/OpenPosition') as $position) {
            $quantity = (string) $position['position'];
            // A position is given whole, then lot by lot when the query asks: the whole only.
            if ('LOT' === (string) $position['levelOfDetail'] || 0 === preg_match('/[1-9]/', $quantity)) {
                continue;
            }
            $positions[] = new AccountPosition(
                (string) $position['symbol'],
                str_starts_with($quantity, '-') ? PositionSide::Short : PositionSide::Long,
                ltrim($quantity, '-'),
                (string) ($position['currency'] ?: 'USD'),
                ((string) $position['costBasisPrice']) ?: (((string) $position['openPrice']) ?: null),
                ((string) $position['markPrice']) ?: null,
                ((string) $position['fifoPnlUnrealized']) ?: null,
                null,
                self::attributesOf($position),
            );
        }

        return $positions;
    }

    public function readFills(
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): iterable {
        $fills = [];
        foreach ($this->statement()->xpath('//Trades/Trade') as $trade) {
            $date = self::dateOf((string) $trade['dateTime']);
            $level = (string) $trade['levelOfDetail'];
            // Executions only, where the query also gives orders and closed lots.
            if (null === $date || $date < $from || (null !== $to && $date > $to) || ('' !== $level && 'EXECUTION' !== $level)) {
                continue;
            }
            $commission = ((string) $trade['ibCommission']) ?: '0';
            $fills[] = new AccountFill(
                (string) $trade['tradeID'],
                (string) $trade['symbol'],
                'SELL' === strtoupper((string) $trade['buySell']) ? FillSide::Sell : FillSide::Buy,
                ltrim((string) $trade['quantity'], '-'),
                (string) $trade['tradePrice'],
                // A commission charged is written negative, a rebate positive: the other way round from AccountFill.
                match (true) {
                    0 === preg_match('/[1-9]/', $commission) => '0',
                    str_starts_with($commission, '-') => substr($commission, 1),
                    default => '-'.$commission,
                },
                (string) ($trade['ibCommissionCurrency'] ?: 'USD'),
                $date,
                ((string) $trade['ibOrderID']) ?: null,
                ((string) $trade['fifoPnlRealized']) ?: null,
                self::attributesOf($trade),
            );
        }
        usort($fills, static fn (AccountFill $first, AccountFill $second): int => $first->dateExecuted <=> $second->dateExecuted);

        return $fills;
    }

    public function readFees(MarketKind $kind): BrokerFees
    {
        return match ($kind) {
            // A share: 0.0035 each, never under 0.35 an order.
            MarketKind::Stock => new BrokerFees(0.0, 0.0, 'USD', 0.0035, 0.35),
            // A currency pair: 0.2 basis point of what is traded, never under 2.
            MarketKind::Forex => new BrokerFees(0.00002, 0.00002, 'USD', 0.0, 2.0),
            // An index contract for difference: 0.005 %, never under 1.
            MarketKind::Cfd => new BrokerFees(0.00005, 0.00005, 'USD', 0.0, 1.0),
            // A futures contract: 0.85 each.
            MarketKind::Future => new BrokerFees(0.0, 0.0, 'USD', 0.85),
            default => throw new BrokerException(sprintf('No published Interactive Brokers fee is kept here for %s markets.', $kind->value)),
        };
    }

    /**
     * The statement of the query: asked for, then fetched once Interactive Brokers has made it.
     *
     * @throws BrokerException unconfigured, out of reach, refused, or not ready in time
     */
    private function statement(): SimpleXMLElement
    {
        if (null !== $this->statement) {
            return $this->statement;
        }
        if (! $this->isConfigured()) {
            throw new BrokerNotConfiguredException('Interactive Brokers is not configured: a Flex token and the id of a Flex query are needed to read the account.');
        }
        $asked = $this->xml('/SendRequest', (string) $this->flexQuery);
        if ('Success' !== (string) $asked->Status) {
            throw new BrokerException(sprintf('Interactive Brokers refused the Flex query: %s %s', $asked->ErrorCode, $asked->ErrorMessage));
        }
        for ($attempt = 1; $attempt <= self::FETCH_ATTEMPTS; ++$attempt) {
            $answer = $this->xml('/GetStatement', (string) $asked->ReferenceCode);
            if ('FlexQueryResponse' === $answer->getName()) {
                return $this->statement = $answer;
            }
            if (self::IN_PROGRESS !== (string) $answer->ErrorCode) {
                throw new BrokerException(sprintf('Interactive Brokers gave no statement: %s %s', $answer->ErrorCode, $answer->ErrorMessage));
            }
            $this->pause($this->fetchPause);
        }

        throw new BrokerException('Interactive Brokers had not made the statement in time.');
    }

    /**
     * @param string $subject what `q` names: the query's id, then the reference of the statement asked
     */
    private function xml(
        string $path,
        string $subject
    ): SimpleXMLElement {
        return $this->request('GET', rtrim($this->url, '/').$path, [
            'query' => ['t' => $this->flexToken, 'q' => $subject, 'v' => self::VERSION],
        ], static function (ResponseInterface $response): SimpleXMLElement {
            $xml = @simplexml_load_string($response->getContent(false));

            return false === $xml
                ? throw new BrokerException(sprintf('Interactive Brokers answered what is not XML (HTTP %d).', $response->getStatusCode()))
                : $xml;
        });
    }

    /**
     * A date as a Flex query writes it, whatever format it was saved with:
     * `20261203`, `2026-12-03`, `20261203;182500`, `2026-12-03, 18:25:00`.
     */
    private static function dateOf(string $text): ?DateTimeImmutable
    {
        $digits = preg_replace('/\D/', '', $text);
        $utc = new \DateTimeZone('UTC');

        return match (strlen($digits)) {
            8 => DateTimeImmutable::createFromFormat('!Ymd', $digits, $utc) ?: null,
            14 => DateTimeImmutable::createFromFormat('!YmdHis', $digits, $utc) ?: null,
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    private static function attributesOf(SimpleXMLElement $element): array
    {
        return array_map('strval', iterator_to_array($element->attributes()));
    }
}
