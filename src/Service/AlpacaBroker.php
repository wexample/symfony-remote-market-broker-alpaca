<?php

namespace Wexample\SymfonyRemoteMarketBrokerAlpaca\Service;

use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\PhpRemote\Interface\RemoteInterface;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountFill;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountPosition;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountTransfer;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerFees;
use Wexample\SymfonyRemoteMarketBroker\Class\ListedMarket;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\TransferDirection;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBroker\Interface\AccountBalanceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\BalanceHistoryReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FeeReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FillReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\MarketListReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PositionReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PriceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\TransferReaderInterface;

/**
 * An Alpaca account, read on its trading API with the account's key.
 *
 * Its worth is Alpaca's `equity` — cash and positions at their last price —,
 * in the account's currency; Alpaca keeps it day after day (`portfolio
 * history`). Its fills are its `FILL` activities: Alpaca charges no
 * commission on them, the regulators' fees come as activities of their own.
 *
 * Its transfers are the activities that move money across its edge: cash
 * deposited (`CSD`) or withdrawn (`CSW`), journaled to or from another Alpaca
 * account (`JNL`, `JNLC`, `JNLS`), moved by ACATS to or from another broker
 * (`ACATC`, `ACATS`), delivered free of payment (`FOPT`). A deposit is in, a
 * withdrawal out; any other, in when its `net_amount` is above zero, out
 * below. Shares moved without an amount said have no worth in dollars to give:
 * they are left out. Dividends, interest and fees (`DIV`, `INT`, `FEE`,
 * `CFEE`…) are the account's own income and costs, not transfers; a `canceled`
 * activity has moved nothing.
 *
 * Its fees are Alpaca's published ones — its API does not say them —: no
 * commission on shares, a first-tier 0.15 % maker and 0.25 % taker on cryptos.
 * A price is the last trade, read on the market data API with the same key:
 * a share's on the IEX feed, the one a free plan reads live.
 *
 * A paper account and a live one have keys of their own, each answering on
 * its address only: `paper-api.alpaca.markets`, `api.alpaca.markets`.
 *
 * Its markets are its assets active and tradable (`/v2/assets`), read with the
 * same key: shares and funds, bought from `FRACTIONAL_NOTIONAL` where Alpaca
 * sells them in fractions, a whole one otherwise; cryptos, at their own
 * smallest order.
 */
class AlpacaBroker implements AccountBalanceReaderInterface, BalanceHistoryReaderInterface, PositionReaderInterface, FillReaderInterface, TransferReaderInterface, FeeReaderInterface, PriceReaderInterface, MarketListReaderInterface, RemoteInterface
{
    public const string DEFAULT_URL = 'https://api.alpaca.markets';

    public const string DATA_URL = 'https://data.alpaca.markets';

    /** The smallest order on a share or a fund sold in fractions, in dollars. */
    private const string FRACTIONAL_NOTIONAL = '1';

    /** The activities a page holds at most. */
    private const int ACTIVITIES_PAGE = 100;

    /** The activities that move money across the account's edge. */
    private const array TRANSFER_TYPES = ['CSD', 'CSW', 'JNL', 'JNLC', 'JNLS', 'ACATC', 'ACATS', 'FOPT'];

    public function __construct(
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly string $url = self::DEFAULT_URL,
        private readonly ?string $apiKey = null,
        private readonly ?string $apiSecret = null,
    ) {
    }

    public function getName(): string
    {
        return 'alpaca';
    }

    public function getKey(): string
    {
        return 'market_broker_alpaca';
    }

    public function getLabel(): string
    {
        return 'Alpaca account';
    }

    public function checkStatus(): RemoteStatus
    {
        if (! $this->isConfigured()) {
            return RemoteStatus::unconfigured('No Alpaca key id or secret.');
        }
        $account = $this->get('/v2/account');

        return match (true) {
            true === ($account['account_blocked'] ?? false) => RemoteStatus::down('Alpaca blocked the account.'),
            'ACTIVE' !== ($account['status'] ?? null) => RemoteStatus::down(sprintf('The account is %s.', $account['status'] ?? 'unknown')),
            default => RemoteStatus::up(str_contains($this->url, 'paper') ? 'A paper account.' : null),
        };
    }

    public function readBalance(): AccountBalance
    {
        $account = $this->get('/v2/account');

        return new AccountBalance(
            (string) $account['equity'],
            $account['currency'] ?? 'USD',
            isset($account['cash']) ? (string) $account['cash'] : null,
            new DateTimeImmutable(),
            $account,
        );
    }

    public function readBalanceHistory(DateTimeInterface $from): iterable
    {
        $utc = new \DateTimeZone('UTC');
        // Without its end, Alpaca stops a month after the start.
        $history = $this->get('/v2/account/portfolio/history', [
            'start' => DateTimeImmutable::createFromInterface($from)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'end' => (new DateTimeImmutable('now', $utc))->format('Y-m-d\TH:i:s\Z'),
            'timeframe' => '1D',
        ]);
        $points = [];
        foreach ($history['timestamp'] ?? [] as $index => $seconds) {
            // A day before the account held anything has no equity.
            $equity = $history['equity'][$index] ?? null;
            if (null !== $equity) {
                $points[] = new AccountBalance(self::text($equity), 'USD', null, new DateTimeImmutable('@'.$seconds));
            }
        }

        return $points;
    }

    public function readPositions(): iterable
    {
        $positions = [];
        foreach ($this->get('/v2/positions') as $position) {
            $positions[] = new AccountPosition(
                $position['symbol'],
                'short' === $position['side'] ? PositionSide::Short : PositionSide::Long,
                ltrim((string) $position['qty'], '-'),
                'USD',
                isset($position['avg_entry_price']) ? (string) $position['avg_entry_price'] : null,
                isset($position['current_price']) ? (string) $position['current_price'] : null,
                isset($position['unrealized_pl']) ? (string) $position['unrealized_pl'] : null,
                null,
                $position,
            );
        }

        return $positions;
    }

    public function readMarkets(): array
    {
        $markets = [];
        foreach ($this->get('/v2/assets', ['status' => 'active']) as $asset) {
            if (! ($asset['tradable'] ?? false)) {
                continue;
            }
            if ('crypto' === ($asset['class'] ?? '')) {
                [$base, $quote] = array_pad(explode('/', (string) $asset['symbol']), 2, 'USD');
                $markets[] = new ListedMarket(
                    $asset['symbol'],
                    $base,
                    $quote,
                    MarketKind::Spot,
                    null,
                    isset($asset['min_order_size']) ? self::text($asset['min_order_size']) : null,
                    isset($asset['min_trade_increment']) ? self::text($asset['min_trade_increment']) : null,
                    isset($asset['price_increment']) ? self::text($asset['price_increment']) : null,
                    data: $asset,
                );

                continue;
            }
            $fractionable = (bool) ($asset['fractionable'] ?? false);
            $markets[] = new ListedMarket(
                $asset['symbol'],
                $asset['symbol'],
                'USD',
                MarketKind::Stock,
                $fractionable ? self::FRACTIONAL_NOTIONAL : null,
                $fractionable ? null : '1',
                $fractionable ? null : '1',
                maxLeverage: ($asset['marginable'] ?? false) ? 4.0 : null,
                data: $asset,
            );
        }

        return $markets;
    }

    public function readFees(MarketKind $kind): BrokerFees
    {
        return match ($kind) {
            MarketKind::Stock => new BrokerFees(0.0, 0.0, 'USD'),
            MarketKind::Spot => new BrokerFees(0.0015, 0.0025, 'USD'),
            default => throw new BrokerException(sprintf('Alpaca trades shares and cryptos, not %s markets.', $kind->value)),
        };
    }

    public function readPrice(string $symbol): string
    {
        // A crypto is a pair, `BTC/USD`; a share a ticker, `SPY`.
        $trade = str_contains($symbol, '/')
            ? ($this->get('/v1beta3/crypto/us/latest/trades', ['symbols' => $symbol], self::DATA_URL)['trades'][$symbol] ?? null)
            : ($this->get('/v2/stocks/'.rawurlencode($symbol).'/trades/latest', ['feed' => 'iex'], self::DATA_URL)['trade'] ?? null);

        return isset($trade['p']) ? self::text($trade['p']) : throw new BrokerException(sprintf('Alpaca has no price for %s.', $symbol));
    }

    public function readFills(
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): iterable {
        $utc = new \DateTimeZone('UTC');
        $query = array_filter([
            'direction' => 'asc',
            'page_size' => self::ACTIVITIES_PAGE,
            'after' => DateTimeImmutable::createFromInterface($from)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'until' => null === $to ? null : DateTimeImmutable::createFromInterface($to)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
        ]);
        $fills = [];
        do {
            $page = $this->get('/v2/account/activities/FILL', $query);
            foreach ($page as $fill) {
                $fills[] = new AccountFill(
                    $fill['id'],
                    $fill['symbol'],
                    'buy' === $fill['side'] ? FillSide::Buy : FillSide::Sell,
                    (string) $fill['qty'],
                    (string) $fill['price'],
                    '0',
                    'USD',
                    new DateTimeImmutable($fill['transaction_time']),
                    $fill['order_id'] ?? null,
                    null,
                    $fill,
                );
            }
            // The next page follows the last activity read.
            $query['page_token'] = end($page)['id'] ?? null;
        } while (self::ACTIVITIES_PAGE === count($page));

        return $fills;
    }

    public function readTransfers(
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): iterable {
        $utc = new \DateTimeZone('UTC');
        $query = array_filter([
            'activity_types' => implode(',', self::TRANSFER_TYPES),
            'direction' => 'asc',
            'page_size' => self::ACTIVITIES_PAGE,
            'after' => DateTimeImmutable::createFromInterface($from)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'until' => null === $to ? null : DateTimeImmutable::createFromInterface($to)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
        ]);
        $transfers = [];
        do {
            $page = $this->get('/v2/account/activities', $query);
            foreach ($page as $activity) {
                $amount = self::text($activity['net_amount'] ?? '0');
                // A canceled activity has moved nothing; one without an amount, nothing said in dollars.
                if ('canceled' === ($activity['status'] ?? null) || 1 !== preg_match('/[1-9]/', $amount)) {
                    continue;
                }
                $transfers[] = new AccountTransfer(
                    $activity['id'],
                    match (true) {
                        'CSD' === $activity['activity_type'] => TransferDirection::In,
                        'CSW' === $activity['activity_type'], str_starts_with($amount, '-') => TransferDirection::Out,
                        default => TransferDirection::In,
                    },
                    ltrim($amount, '-'),
                    $activity['currency'] ?? 'USD',
                    // `after` and `until` read the creation; an older answer has its date only.
                    new DateTimeImmutable($activity['created_at'] ?? $activity['date'], $utc),
                    data: $activity,
                );
            }
            // The next page follows the last activity read.
            $query['page_token'] = end($page)['id'] ?? null;
        } while (self::ACTIVITIES_PAGE === count($page));

        return $transfers;
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<mixed>
     *
     * @throws BrokerException unconfigured, out of reach, or refused
     */
    private function get(
        string $path,
        array $query = [],
        ?string $url = null
    ): array {
        if (! $this->isConfigured()) {
            throw new BrokerNotConfiguredException('Alpaca is not configured: a key id and its secret are needed.');
        }

        try {
            $response = $this->httpClient->request('GET', rtrim($url ?? $this->url, '/').$path, [
                'query' => $query,
                'headers' => ['APCA-API-KEY-ID' => $this->apiKey, 'APCA-API-SECRET-KEY' => $this->apiSecret],
            ]);
            if (200 !== $response->getStatusCode()) {
                throw new BrokerException(sprintf('Alpaca refused %s: HTTP %d %s', $path, $response->getStatusCode(), $response->getContent(false)));
            }

            return $response->toArray();
        } catch (ExceptionInterface $exception) {
            throw new BrokerException('Alpaca is out of reach: '.$exception->getMessage(), 0, $exception);
        }
    }

    private function isConfigured(): bool
    {
        return null !== $this->httpClient && '' !== (string) $this->apiKey && '' !== (string) $this->apiSecret;
    }

    /** A number Alpaca sends in JSON, as decimal text: without the exponent a float may be printed with. */
    private static function text(int|float|string $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        $text = rtrim(rtrim(number_format((float) $value, 8, '.', ''), '0'), '.');

        return '' === $text || '-0' === $text ? '0' : $text;
    }
}
