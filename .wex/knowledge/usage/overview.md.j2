## Configuration

```yaml
wexample_symfony_remote_market_broker_alpaca:
    url: 'https://paper-api.alpaca.markets'   # default https://api.alpaca.markets, the live account
    api_key: '%env(ALPACA_KEY)%'
    api_secret: '%env(ALPACA_SECRET)%'
```

Without configuration, every value comes from the environment: `url` from `ALPACA_API_URL` too, else its default.

The key defaults to the `ALPACA_KEY` and `ALPACA_SECRET` environment variables. Missing, the broker's status reads Unconfigured and every reading throws `BrokerNotConfiguredException`, a `BrokerException`.

`options` takes php-api's `ClientOptions`, as every remote of symfony-remote does (`timeout`, in seconds). A signed request is signed once: keep `retries` at zero, or its delay short.

A paper account and a live one have keys of their own, each answering on its address only: a paper key gets `401` on `api.alpaca.markets`.

## What it reads

`AlpacaBroker` (named `alpaca`):

- `readBalance()`: the account's `equity` — cash and positions at their last price —, `cash` as what is available, in the account's currency.
- `readBalanceHistory($from)`: Alpaca's portfolio history, a point a day, the days before the account held anything left out.
- `readPositions()`: its positions, a short one above zero with its side.
- `readFills($from, $to)`: its `FILL` activities, oldest first, page after page; their fee is `0` — Alpaca charges no commission, the regulators' fees come as activities of their own.

`checkStatus()` reads the account: down when Alpaca blocked it or it is not active, up and said so for a paper account.

## Fees, prices, paper

- `readFees($kind)`: Alpaca's published fees, its API not saying them — no commission on shares (`MarketKind::Stock`), 0.15 % maker and 0.25 % taker on cryptos (`MarketKind::Spot`, first tier).
- `readPrice($symbol)`: the last trade on the market data API (`data.alpaca.markets`), with the same key — a share's (`SPY`) on the IEX feed, a crypto's (`BTC/USD`) on Alpaca's own.

Both readable, the account has its paper twin `alpaca_paper` (`PaperBrokerFactory`) — a simulation of this package's, apart from Alpaca's own paper account.
