<?php

namespace Wexample\SymfonyRemoteMarketBrokerIbkr\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Class\RemoteRegistry;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\SymfonyRemote\Tests\Traits\TestCase\RemoteTestCaseTrait;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBrokerIbkr\DependencyInjection\WexampleSymfonyRemoteMarketBrokerIbkrExtension;
use Wexample\SymfonyRemoteMarketBrokerIbkr\Service\IbkrBroker;

class IbkrBrokerTest extends TestCase
{
    use RemoteTestCaseTrait;

    public function testItFollowsTheNormOfTheRemotes(): void
    {
        $build = static fn (HttpClientInterface $client): IbkrBroker => new IbkrBroker($client, IbkrBroker::DEFAULT_URL, 'token', '42', 0.0, new ClientOptions(retries: 3, retryDelay: 30));

        $this->assertRemoteIsNamed($build(new MockHttpClient([])));
        $this->assertRemoteChecksOnce($build);
        $this->assertRemoteReadsUnconfigured(static fn (HttpClientInterface $client): IbkrBroker => new IbkrBroker($client));
    }

    public function testTheTokenItsAddressesCarryIsKeptByNoOne(): void
    {
        $this->assertRemoteKeepsNoSecret(
            static fn (HttpClientInterface $client): IbkrBroker => new IbkrBroker($client, IbkrBroker::DEFAULT_URL, 'fl3x-t0k3n-1234', '42', 0.0),
            static fn (IbkrBroker $broker) => $broker->readBalance(),
            ['fl3x-t0k3n-1234']
        );
    }

    public function testAServerOutOfReachIsABrokerException(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host']));

        try {
            (new IbkrBroker($client, IbkrBroker::DEFAULT_URL, 'token', '42', 0.0, new ClientOptions()))->readBalance();
            $this->fail('No exception.');
        } catch (BrokerException $exception) {
            $this->assertNotInstanceOf(BrokerNotConfiguredException::class, $exception);
            $this->assertSame('Interactive Brokers is out of reach: Could not resolve host', $exception->getMessage());
        }
    }

    public function testTheTokenIsNeitherInTheFailureOfAStatementOutOfReachNorInTheStatusReadFromIt(): void
    {
        // Nothing comes: the transport says the address it waited on, the token with it.
        $build = static fn (): IbkrBroker => new IbkrBroker(new MockHttpClient(static fn (): MockResponse => new MockResponse([''])), IbkrBroker::DEFAULT_URL, 'fl3x-t0k3n-1234', '42', 0.0);

        try {
            $build()->readBalance();
            $this->fail('No exception.');
        } catch (BrokerException $exception) {
            $this->assertStringStartsWith('Interactive Brokers is out of reach: Idle timeout reached', $exception->getMessage());
            $this->assertStringNotContainsString('fl3x-t0k3n-1234', $exception->getMessage());
        }

        // What `remote:status`, the status API and an incident then show.
        $status = (new RemoteRegistry([$build()]))->check(IbkrBroker::KEY);

        $this->assertSame(RemoteState::Down, $status->state);
        $this->assertStringContainsString('/SendRequest?t=[redacted]&q=42&v=3', (string) $status->message);
        $this->assertStringNotContainsString('fl3x-t0k3n-1234', (string) $status->message);
    }

    public function testTheExtensionBuildsItFromTheBundlesConfiguration(): void
    {
        $broker = $this->buildRemoteService(new WexampleSymfonyRemoteMarketBrokerIbkrExtension(), IbkrBroker::class, ['options' => ['timeout' => 20]]);

        $this->assertEquals(new ClientOptions(timeout: 20), (new ReflectionProperty($broker, 'options'))->getValue($broker));
        $this->assertSame(IbkrBroker::DEFAULT_URL, (new ReflectionProperty($broker, 'url'))->getValue($broker));
    }

    private const string ASKED = '<FlexStatementResponse><Status>Success</Status><ReferenceCode>REF1</ReferenceCode></FlexStatementResponse>';

    private const string IN_PROGRESS = '<FlexStatementResponse><Status>Warn</Status><ErrorCode>1019</ErrorCode><ErrorMessage>Statement generation in progress.</ErrorMessage></FlexStatementResponse>';

    private const string STATEMENT = <<<'XML'
        <FlexQueryResponse queryName="portfolio" type="AF">
          <FlexStatements count="1">
            <FlexStatement accountId="U0000000" fromDate="20261101" toDate="20261204">
              <AccountInformation accountId="U0000000" currency="EUR"/>
              <EquitySummaryInBase>
                <EquitySummaryByReportDateInBase reportDate="20261204" cash="60.5" total="101.25"/>
                <EquitySummaryByReportDateInBase reportDate="20261203" cash="100" total="100"/>
              </EquitySummaryInBase>
              <OpenPositions>
                <OpenPosition symbol="SPY" position="-2" markPrice="600" costBasisPrice="610.5" fifoPnlUnrealized="21" currency="USD" levelOfDetail="SUMMARY"/>
                <OpenPosition symbol="SPY" position="-2" markPrice="600" costBasisPrice="610.5" currency="USD" levelOfDetail="LOT"/>
              </OpenPositions>
              <Trades>
                <Trade tradeID="2" symbol="SPY" buySell="SELL" quantity="-2" tradePrice="610.5" ibCommission="-0.35" ibCommissionCurrency="USD" dateTime="20261204;153000" ibOrderID="77" levelOfDetail="EXECUTION"/>
                <Trade tradeID="1" symbol="EUR.USD" buySell="BUY" quantity="100" tradePrice="1.08" ibCommission="-2" ibCommissionCurrency="USD" dateTime="2026-12-03, 09:15:00" fifoPnlRealized="0" levelOfDetail="EXECUTION"/>
                <Trade tradeID="2" symbol="SPY" buySell="SELL" quantity="-2" tradePrice="610.5" dateTime="20261204;153000" levelOfDetail="ORDER"/>
              </Trades>
            </FlexStatement>
          </FlexStatements>
        </FlexQueryResponse>
        XML;

    /** @var list<string> */
    private array $urls = [];

    public function testTheBalanceIsTheLastClosesNetAssetValueInTheBaseCurrency(): void
    {
        $balance = $this->broker([self::ASKED, self::STATEMENT])->readBalance();

        $this->assertSame(['101.25', 'EUR', '60.5', '2026-12-04'], [$balance->equity, $balance->currencyCode, $balance->available, $balance->readAt->format('Y-m-d')]);
        $this->assertStringContainsString('/SendRequest?t=token&q=42&v=3', $this->urls[0]);
        $this->assertStringContainsString('/GetStatement?t=token&q=REF1&v=3', $this->urls[1]);
    }

    public function testOneStatementAnswersEveryReadingUntilReset(): void
    {
        $broker = $this->broker([self::ASKED, self::STATEMENT, self::ASKED, self::STATEMENT]);

        $history = [...$broker->readBalanceHistory(new DateTimeImmutable('2026-12-01'))];
        $positions = [...$broker->readPositions()];
        $fills = [...$broker->readFills(new DateTimeImmutable('2026-12-01'))];

        $this->assertCount(2, $this->urls);
        $this->assertSame(['100', '101.25'], array_map(static fn (AccountBalance $point): string => $point->equity, $history));
        // The whole position, not its lots.
        $this->assertCount(1, $positions);
        $this->assertSame([PositionSide::Short, '2', '610.5', '21'], [$positions[0]->side, $positions[0]->quantity, $positions[0]->entryPrice, $positions[0]->unrealizedPnl]);
        // Executions only, oldest first, the commission turned to a fee.
        $this->assertSame(['1', '2'], [$fills[0]->externalId, $fills[1]->externalId]);
        $this->assertSame([FillSide::Buy, '100', '2', '2026-12-03 09:15'], [$fills[0]->side, $fills[0]->quantity, $fills[0]->fee, $fills[0]->dateExecuted->format('Y-m-d H:i')]);
        $this->assertSame([FillSide::Sell, '2', '0.35'], [$fills[1]->side, $fills[1]->quantity, $fills[1]->fee]);

        $broker->reset();
        $broker->readBalance();
        $this->assertCount(4, $this->urls);
    }

    public function testAStatementNotReadyIsAskedAgain(): void
    {
        $balance = $this->broker([self::ASKED, self::IN_PROGRESS, self::IN_PROGRESS, self::STATEMENT])->readBalance();

        $this->assertSame('101.25', $balance->equity);
        $this->assertCount(4, $this->urls);
    }

    public function testARefusedTokenIsABrokerException(): void
    {
        $this->expectException(BrokerException::class);
        $this->expectExceptionMessage('1012');
        $this->broker(['<FlexStatementResponse><Status>Fail</Status><ErrorCode>1012</ErrorCode><ErrorMessage>Token has expired.</ErrorMessage></FlexStatementResponse>'])->readBalance();
    }

    public function testItsPublishedFeesAreReadWithoutAToken(): void
    {
        $broker = new IbkrBroker(new MockHttpClient([]));

        $this->assertSame(RemoteState::Unconfigured, $broker->checkStatus()->state);
        // Ten shares: the minimum of an order; a thousand: 0.0035 each.
        $this->assertSame([0.35, 3.5], [$broker->readFees(MarketKind::Stock)->of(6000, 10), $broker->readFees(MarketKind::Stock)->of(600000, 1000)]);
        $this->assertSame(2.0, $broker->readFees(MarketKind::Forex)->of(10000, 10000));
        $this->expectException(BrokerException::class);
        $broker->readFees(MarketKind::Perpetual);
    }

    /**
     * @param list<string> $answers the XML answered, in order
     */
    private function broker(array $answers): IbkrBroker
    {
        $client = new MockHttpClient(function (string $method, string $url) use (&$answers): MockResponse {
            $this->urls[] = $url;

            return new MockResponse(array_shift($answers));
        });

        return new IbkrBroker($client, IbkrBroker::DEFAULT_URL, 'token', '42', 0.0);
    }
}
