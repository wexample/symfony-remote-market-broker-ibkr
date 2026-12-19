## Configuration

```yaml
wexample_symfony_remote_market_broker_ibkr:
    flex_token: '%env(IBKR_FLEX_TOKEN)%'
    flex_query: '%env(IBKR_FLEX_QUERY_ID)%'
```

Both default to the `IBKR_FLEX_TOKEN` and `IBKR_FLEX_QUERY_ID` environment variables. Without them the account reads Unconfigured and is not read; its fees are, all the same.

`options` takes php-api's `ClientOptions`, as every remote of symfony-remote does (`timeout`, in seconds). Its status asks for a statement and waits for it: Flex has no lighter question.

In Client Portal, *Performance & Reports → Flex Queries*: create an **Activity Flex Query** holding the sections *Account Information*, *Net Asset Value (NAV) in Base*, *Open Positions* and *Trades*, over the period wanted (the last 365 days); then enable the *Flex Web Service* and copy its token. The token reads statements and nothing else.

## What it reads

`IbkrBroker` (named `ibkr`) asks for the query's statement (`SendRequest`), fetches it once Interactive Brokers has made it (`GetStatement`, asked again while it answers `1019`), and keeps it until the service is reset: few requests a minute are allowed.

- `readBalance()`, `readBalanceHistory($from)`: the Net Asset Value in the account's base currency, a point a day at its close. **Not live**: the last point is the last close.
- `readPositions()`: the open positions, each whole — not lot by lot —, the side from the quantity's sign.
- `readFills($from, $to)`: the executions of the query's period, the commission turned to a fee. Their time is the account's time zone, read as UTC.
- `readFees($kind)`: its published tiered pricing, in US dollars, its API not saying them — a share 0.0035 each and never under 0.35 an order; a currency pair 0.2 basis point, never under 2; an index contract for difference 0.005 %, never under 1; a futures contract 0.85 each. To check against Interactive Brokers' own page before relying on them.

Written from the documented Flex format and tested on a sample statement: not yet run against a real account.

## Paper

Its prices cannot be read over HTTP: for `ibkr_paper`, an app registers a `PriceReaderInterface` named `ibkr` reading its own source — its bars.
