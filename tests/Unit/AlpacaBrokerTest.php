<?php

namespace Wexample\SymfonyRemoteMarketBrokerAlpaca\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\SymfonyRemote\Tests\Traits\TestCase\RemoteTestCaseTrait;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountTransfer;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\TransferDirection;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBrokerAlpaca\Service\AlpacaBroker;

class AlpacaBrokerTest extends TestCase
{
    use RemoteTestCaseTrait;

    public function testItFollowsTheNormOfTheRemotes(): void
    {
        $build = static fn (HttpClientInterface $client): AlpacaBroker => new AlpacaBroker($client, 'https://paper-api.alpaca.markets', 'key', 'secret', new ClientOptions(retries: 3, retryDelay: 30));

        $this->assertRemoteIsNamed($build(new MockHttpClient([])));
        $this->assertRemoteChecksOnce($build);
        $this->assertRemoteReadsUnconfigured(static fn (HttpClientInterface $client): AlpacaBroker => new AlpacaBroker($client));
    }

    public function testARefusalThatMayNotLastIsAskedAgainWhenTheOptionsAllow(): void
    {
        $build = static fn (MockHttpClient $client): AlpacaBroker => new AlpacaBroker($client, 'https://paper-api.alpaca.markets', 'key', 'secret', new ClientOptions(retries: 1, retryDelay: 0));
        $client = new MockHttpClient([new MockResponse('Service unavailable', ['http_code' => 503]), new MockResponse('{"trade": {"p": 189.5}}')]);

        $this->assertSame('189.5', $build($client)->readPrice('AAPL'));
        $this->assertSame(2, $client->getRequestsCount());

        // A key refused will not be accepted a moment later.
        $refused = new MockHttpClient([new MockResponse('Forbidden', ['http_code' => 401]), new MockResponse('{}')]);

        try {
            $build($refused)->readPrice('AAPL');
            $this->fail('No exception.');
        } catch (BrokerException $exception) {
            $this->assertStringContainsString('HTTP 401', $exception->getMessage());
        }

        $this->assertSame(1, $refused->getRequestsCount());
    }

    public function testAServerOutOfReachIsABrokerException(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host']));

        try {
            (new AlpacaBroker($client, 'https://paper-api.alpaca.markets', 'key', 'secret', new ClientOptions()))->readBalance();
            $this->fail('No exception.');
        } catch (BrokerException $exception) {
            $this->assertNotInstanceOf(BrokerNotConfiguredException::class, $exception);
            $this->assertSame('Alpaca is out of reach: Could not resolve host', $exception->getMessage());
        }
    }

    /** @var list<array{url: string, headers: list<string>}> */
    private array $requests = [];

    public function testTheBalanceIsTheAccountsEquityItsCashAvailable(): void
    {
        $balance = $this->broker([['equity' => '98866.22', 'cash' => '98000.5', 'currency' => 'USD', 'status' => 'ACTIVE']])->readBalance();

        $this->assertSame(['98866.22', '98000.5', 'USD'], [$balance->equity, $balance->available, $balance->currencyCode]);
        $this->assertSame('https://paper-api.alpaca.markets/v2/account', $this->requests[0]['url']);
        $this->assertContains('APCA-API-KEY-ID: key', $this->requests[0]['headers']);
        $this->assertContains('APCA-API-SECRET-KEY: secret', $this->requests[0]['headers']);
    }

    public function testTheHistoryLeavesOutTheDaysWithoutEquity(): void
    {
        $history = [...$this->broker([[
            'timestamp' => [1764547200, 1764633600, 1764720000],
            'equity' => [null, 100000, 98866.22],
        ]])->readBalanceHistory(new DateTimeImmutable('2025-12-01'))];

        $this->assertSame([['2025-12-02', '100000'], ['2025-12-03', '98866.22']], array_map(
            static fn (AccountBalance $point): array => [$point->readAt->format('Y-m-d'), $point->equity],
            $history,
        ));
        $this->assertStringContainsString('start=2025-12-01T00:00:00Z', $this->requests[0]['url']);
        $this->assertStringContainsString('&end=', $this->requests[0]['url']);
    }

    public function testAShortPositionIsReadAboveZero(): void
    {
        $positions = [...$this->broker([[
            ['symbol' => 'SPY', 'side' => 'short', 'qty' => '-3', 'avg_entry_price' => '600.1', 'current_price' => '598', 'unrealized_pl' => '6.3'],
        ]])->readPositions()];

        $this->assertSame(['SPY', PositionSide::Short, '3', '598'], [$positions[0]->symbol, $positions[0]->side, $positions[0]->quantity, $positions[0]->markPrice]);
    }

    public function testFillsAreReadPageAfterPageAShortSaleASell(): void
    {
        $fill = static fn (int $index, string $side): array => [
            'id' => 'a'.$index, 'symbol' => 'SPY', 'side' => $side, 'qty' => '1', 'price' => '600',
            'transaction_time' => '2025-12-02T15:00:00.123Z', 'order_id' => 'o'.$index,
        ];

        $fills = [...$this->broker([
            array_map(static fn (int $index): array => $fill($index, 'buy'), range(1, 100)),
            [$fill(101, 'sell_short')],
        ])->readFills(new DateTimeImmutable('2025-12-01'))];

        $this->assertCount(101, $fills);
        $this->assertSame([FillSide::Sell, '0', 'USD'], [end($fills)->side, end($fills)->fee, end($fills)->feeCurrencyCode]);
        $this->assertStringContainsString('page_token=a100', $this->requests[1]['url']);
    }

    public function testTransfersAreTheMoneyAcrossTheAccountsEdgeWithdrawalsOut(): void
    {
        $transfers = [...$this->broker([[
            ['id' => 'd1', 'activity_type' => 'CSD', 'net_amount' => '5000', 'status' => 'executed', 'created_at' => '2025-12-02T10:00:00Z', 'date' => '2025-12-02'],
            ['id' => 'w1', 'activity_type' => 'CSW', 'net_amount' => '-1200.5', 'status' => 'executed', 'created_at' => '2025-12-03T10:00:00Z', 'date' => '2025-12-03'],
            ['id' => 'j1', 'activity_type' => 'JNLC', 'net_amount' => -300, 'date' => '2025-12-04'],
            ['id' => 'w2', 'activity_type' => 'CSW', 'net_amount' => '-80', 'status' => 'canceled', 'date' => '2025-12-05'],
            ['id' => 's1', 'activity_type' => 'JNLS', 'net_amount' => '0', 'symbol' => 'SPY', 'qty' => '2', 'date' => '2025-12-06'],
        ]])->readTransfers(new DateTimeImmutable('2025-12-01'), new DateTimeImmutable('2025-12-31'))];

        $this->assertSame([
            ['d1', TransferDirection::In, '5000', 'USD', '2025-12-02 10:00'],
            ['w1', TransferDirection::Out, '1200.5', 'USD', '2025-12-03 10:00'],
            ['j1', TransferDirection::Out, '300', 'USD', '2025-12-04 00:00'],
        ], array_map(
            static fn (AccountTransfer $transfer): array => [$transfer->externalId, $transfer->direction, $transfer->amount, $transfer->currencyCode, $transfer->occurredAt->format('Y-m-d H:i')],
            $transfers,
        ));
        $url = urldecode($this->requests[0]['url']);
        $this->assertStringStartsWith('https://paper-api.alpaca.markets/v2/account/activities?', $url);
        $this->assertStringContainsString('activity_types=CSD,CSW,JNL,JNLC,JNLS,ACATC,ACATS,FOPT', $url);
        $this->assertStringContainsString('direction=asc', $url);
        $this->assertStringContainsString('after=2025-12-01T00:00:00Z', $url);
        $this->assertStringContainsString('until=2025-12-31T00:00:00Z', $url);
    }

    public function testTransfersAreReadPageAfterPage(): void
    {
        $deposit = static fn (int $index): array => [
            'id' => 't'.$index, 'activity_type' => 'CSD', 'net_amount' => '10', 'status' => 'executed', 'date' => '2025-12-02',
        ];

        $transfers = [...$this->broker([
            array_map($deposit, range(1, 100)),
            [$deposit(101)],
        ])->readTransfers(new DateTimeImmutable('2025-12-01'))];

        $this->assertCount(101, $transfers);
        $this->assertSame('t101', end($transfers)->externalId);
        $this->assertStringNotContainsString('until=', $this->requests[0]['url']);
        $this->assertStringContainsString('page_token=t100', $this->requests[1]['url']);
    }

    public function testABlockedAccountIsDownAPaperOneSaidSo(): void
    {
        $this->assertSame(RemoteState::Down, $this->broker([['status' => 'ACTIVE', 'account_blocked' => true]])->checkStatus()->state);
        $status = $this->broker([['status' => 'ACTIVE', 'account_blocked' => false]])->checkStatus();
        $this->assertSame([RemoteState::Up, 'A paper account.'], [$status->state, $status->message]);
    }

    public function testARefusedKeyIsABrokerException(): void
    {
        $this->expectException(BrokerException::class);
        $this->expectExceptionMessage('HTTP 401');
        $this->broker([new MockResponse('{"message":"unauthorized."}', ['http_code' => 401])])->readBalance();
    }

    public function testWithoutItsKeyItReadsUnconfigured(): void
    {
        $this->assertSame(RemoteState::Unconfigured, (new AlpacaBroker(new MockHttpClient([]), AlpacaBroker::DEFAULT_URL, '', ''))->checkStatus()->state);
    }

    public function testSharesCostNoCommissionCryptosTheFirstTier(): void
    {
        $broker = $this->broker([]);

        $this->assertSame([0.0, 0.0], [$broker->readFees(MarketKind::Stock)->makerRate, $broker->readFees(MarketKind::Stock)->takerRate]);
        $this->assertSame([0.0015, 0.0025], [$broker->readFees(MarketKind::Spot)->makerRate, $broker->readFees(MarketKind::Spot)->takerRate]);
        $this->expectException(BrokerException::class);
        $broker->readFees(MarketKind::Perpetual);
    }

    public function testAPriceIsTheLastTradeOnTheMarketDataApiAShareOrACrypto(): void
    {
        $this->assertSame('728.21', $this->broker([['symbol' => 'SPY', 'trade' => ['p' => 728.21]]])->readPrice('SPY'));
        $this->assertSame('https://data.alpaca.markets/v2/stocks/SPY/trades/latest?feed=iex', end($this->requests)['url']);

        $this->assertSame('46083', $this->broker([['trades' => ['BTC/USD' => ['p' => 46083]]]])->readPrice('BTC/USD'));
        $this->assertStringStartsWith('https://data.alpaca.markets/v1beta3/crypto/us/latest/trades', end($this->requests)['url']);
    }

    public function testItsMarketsAreItsTradableAssetsSharesInFractionsFromADollar(): void
    {
        $markets = $this->broker([[
            ['symbol' => 'TLT', 'class' => 'us_equity', 'tradable' => true, 'fractionable' => true, 'marginable' => true],
            ['symbol' => 'ODD', 'class' => 'us_equity', 'tradable' => true, 'fractionable' => false, 'marginable' => false],
            ['symbol' => 'NOPE', 'class' => 'us_equity', 'tradable' => false],
            ['symbol' => 'BTC/USD', 'class' => 'crypto', 'tradable' => true, 'min_order_size' => '0.000021', 'min_trade_increment' => '0.000000001', 'price_increment' => '1'],
        ]])->readMarkets();

        $this->assertCount(3, $markets);
        $this->assertSame(['TLT', MarketKind::Stock, '1', null, 4.0], [$markets[0]->baseAsset, $markets[0]->kind, $markets[0]->minNotional, $markets[0]->minQuantity, $markets[0]->maxLeverage]);
        $this->assertSame([null, '1'], [$markets[1]->minNotional, $markets[1]->minQuantity]);
        $this->assertSame(['BTC', 'USD', MarketKind::Spot, '0.000021'], [$markets[2]->baseAsset, $markets[2]->quoteAsset, $markets[2]->kind, $markets[2]->minQuantity]);
    }


    /**
     * @param list<mixed> $answers each a body to send as JSON, or a MockResponse
     */
    private function broker(array $answers): AlpacaBroker
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->requests[] = ['url' => $url, 'headers' => $options['headers'] ?? []];
            $answer = array_shift($answers);

            return $answer instanceof MockResponse ? $answer : new MockResponse(json_encode($answer));
        });

        return new AlpacaBroker($client, 'https://paper-api.alpaca.markets', 'key', 'secret');
    }
}
