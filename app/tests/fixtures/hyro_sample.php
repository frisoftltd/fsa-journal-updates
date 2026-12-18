<?php
// Hyro paste fixtures for importer tests. Tables are the raw terminal copy of 18 Dec 2026;
// Details is a transcription of the panel's screenshots.

$TH = "Closed\tSymbol\tDirection\tQty\tEntry\tClose\tROE\tRealized P&L\t\n17 Dec, 12:30\tSOLUSDT\tShort\t41.5\t\$55.610\t\$56.800\t-22.15%\t-\$51.11\t\nDetails\n";

$OH = <<<TXT
Time    Symbol    Side    Type    Price    Filled / Qty    Avg fill    Fee    Status
18/12, 11:02:42    VVVUSDT    Buy    Market    Market    48.14 / 48.14    \$26.5193    \$0.51    Filled
18/12, 11:02:42    VVVUSDT    Sell    TP · reduce    Market    0 / 48.14    —    —    Waiting for trigger
18/12, 11:02:42    VVVUSDT    Sell    SL · reduce    Market    0 / 48.14    —    —    Waiting for trigger
17/12, 10:05:22    LTCUSDT    Buy    Market    Market    78.5 / 78.5    \$40.09    \$1.26    Filled
17/12, 10:05:22    LTCUSDT    Sell    SL · reduce    Market    0 / 78.5    —    —    Waiting for trigger
17/12, 10:05:22    LTCUSDT    Sell    TP · reduce    Market    0 / 78.5    —    —    Waiting for trigger
16/12, 08:11:02    SOLUSDT    Buy    TP · reduce    Market    0 / 41.5    —    —    Cancelled
16/12, 08:11:02    SOLUSDT    Buy    SL · reduce    Market    41.5 / 41.5    \$56.800    \$0.94    Filled
16/12, 08:11:02    SOLUSDT    Sell    Market    Market    41.5 / 41.5    \$55.610    \$0.92    Filled
TXT;

$POS = "Coin Size Position Value (USDT) Initial Margin Maintenance Margin Entry Price Mark Price Unrealized PnL Challenge PnL Liq. Price Breach Est. TP/SL\n"
     . "LTCUSDT 10x Cross LONG 78.5 \$3,232.63 \$324.40 \$22.79 \$40.09 \$41.18 \$85.22 (+2.64%) -\$1.72\n"
     . "VVVUSDT 10x Cross LONG 48.14 \$1,333.90 \$133.85 \$33.81 \$26.5193 \$27.7088 \$57.26 (+4.29%) -\$0.57\n";

$DET = 'Overview Opened 16 Dec 2026, 08:11 Closed 17 Dec 2026, 12:30 Duration 1d 4h Closing order ID 382b05b9-fc30-4997-b40f-28a3bb60981d '
     . 'Entry price $55.610 Leverage 10x Used margin $230.78 ROE -22.15% Close price $56.800 Quantity 41.5 SOL ($2,307.82) Protected not tracked in this environment yet Realized PnL -$51.11 '
     . 'PnL Breakdown Total Net PnL -51.11 Total Gross PnL -49.39 Realized Net PnL -51.11 Realized Gross PnL -49.39 Transaction Costs -1.73 '
     . 'Commissions -1.87 open -0.92 close -0.94 Funding Fee +0.14 Slippage 0.42 open 0.42 close 0.00 Trigger gap 0.000 '
     . 'Triggered 17 Dec, 12:30:23.981 at 56.800 Last price at trigger 56.800 Filled 17 Dec, 12:30:30.348 at 56.800 Execution delay adjustment -0.830';

$BF = "BNBUSDT Perpetual\nLong\n5X\nIsolated\nClose All\nStop Loss\nOpening Time\n2026-09-14 06:08:19\nAverage price\n723.41 USDT\nRealized PnL\n-98.68USDT\nLiquidation Qty\n6.75 BNB\nLiquidate Date\n2026-09-15 20:49:24\n";

$TH_HEAD = 'Closed Symbol Direction Qty Entry Close ROE Realized P&L';
$OH_HEAD = 'Time Symbol Side Type Price Filled / Qty Avg fill Fee Status';

return compact('TH', 'OH', 'POS', 'DET', 'BF', 'TH_HEAD', 'OH_HEAD');
