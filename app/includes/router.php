
<?php
/**
 * FundedControl — API Router v3.0.0
 * Maps every action to its controller. Adding a feature = 1 new controller + 1 route line.
 */

$action = $_GET['action'] ?? '';

$routes = [
    // Profile
    'get_user'              => ['ProfileController', 'getUser'],
    'update_profile'        => ['ProfileController', 'updateProfile'],
    'update_settings'       => ['ProfileController', 'updateSettings'],
    // Challenges
    'get_challenges'        => ['ChallengeController', 'getAll'],
    'get_active_challenge'  => ['ChallengeController', 'getActive'],
    'add_challenge'         => ['ChallengeController', 'add'],
    'update_challenge'      => ['ChallengeController', 'update'],
    'delete_challenge'      => ['ChallengeController', 'delete'],
    'switch_challenge'      => ['ChallengeController', 'switchTo'],
    'get_ladder_tiers'      => ['ChallengeController', 'getLadder'],
    'save_ladder_tiers'     => ['ChallengeController', 'saveLadder'],
    // Trades
    'get_trades'            => ['TradeController', 'getAll'],
    'add_trade'             => ['TradeController', 'add'],
    'update_trade'          => ['TradeController', 'update'],
    'delete_trade'          => ['TradeController', 'delete'],
    'bulk_set_trade_strategy' => ['TradeController', 'bulkSetStrategy'],
    // Stats
    'get_stats'             => ['StatsController', 'getStats'],
    // Alerts
    'get_alerts'            => ['AlertController', 'getAlerts'],
    // Calculator
    'calculate_risk'        => ['CalculatorController', 'calculate'],
    'size_preview'          => ['CalculatorController', 'sizePreview'],
    'auto_risk_preview'     => ['CalculatorController', 'autoRiskPreview'],
    'get_risk_status'       => ['CalculatorController', 'getRiskStatus'],
    'custom_risk_preview'   => ['CalculatorController', 'customRiskPreview'],
    // Pairs
    'get_pairs'             => ['PairController', 'getAll'],
    'add_pair'              => ['PairController', 'add'],
    'delete_pair'           => ['PairController', 'delete'],
    // Import
    'import_trades'         => ['ImportController', 'import'],
    // Bitfunded paste importer (v3.14.0)
    'preview_bitfunded_import' => ['BitfundedImportController', 'preview'],
    'confirm_bitfunded_import' => ['BitfundedImportController', 'confirm'],
    // Hyro paste importer
    'preview_hyro_import'   => ['HyroImportController', 'preview'],
    'confirm_hyro_import'   => ['HyroImportController', 'confirm'],
    // Strategy
    'get_strategy_trades'   => ['StrategyController', 'getAll'],
    'get_strategy_stats'    => ['StrategyController', 'getStats'],
    'add_strategy_trade'    => ['StrategyController', 'add'],
    'delete_strategy_trade' => ['StrategyController', 'delete'],
    // Reviews (manual, legacy)
    'get_reviews'           => ['ReviewController', 'getAll'],
    'save_review'           => ['ReviewController', 'save'],
    // Review Engine (behavioral, automatic)
    'get_review'            => ['ReviewEngineController', 'getReview'],
    'get_review_periods'    => ['ReviewEngineController', 'listPeriods'],
    // Strategy Builder (dynamic strategies)
    'get_strategies'        => ['StrategyBuilderController', 'getAll'],
    'add_strategy'          => ['StrategyBuilderController', 'add'],
    'update_strategy'       => ['StrategyBuilderController', 'update'],
    'delete_strategy'       => ['StrategyBuilderController', 'delete'],
    'save_strategy_vars'    => ['StrategyBuilderController', 'saveVariables'],
    'get_leaderboard'       => ['StrategyBuilderController', 'getLeaderboard'],
    // Report Card (v3.18.0)
    'get_report_card'                       => ['ReportCardController', 'getCard'],
    'save_report_card'                      => ['ReportCardController', 'saveCard'],
    'get_report_card_history'               => ['ReportCardController', 'getHistory'],
    'finalize_report_card'                  => ['ReportCardController', 'finalize'],
    'reopen_report_card'                    => ['ReportCardController', 'reopen'],
    'start_report_card_block'               => ['ReportCardController', 'startBlock'],
    'stop_report_card_block'                => ['ReportCardController', 'stopBlock'],
    'add_report_card_block'                 => ['ReportCardController', 'addBlock'],
    'update_report_card_block'              => ['ReportCardController', 'updateBlock'],
    'delete_report_card_block'              => ['ReportCardController', 'deleteBlock'],
    'reorder_report_card_blocks'            => ['ReportCardController', 'reorderBlocks'],
    'get_report_card_templates'             => ['ReportCardController', 'getTemplates'],
    'add_report_card_template'              => ['ReportCardController', 'addTemplate'],
    'update_report_card_template'           => ['ReportCardController', 'updateTemplate'],
    'delete_report_card_template'           => ['ReportCardController', 'deleteTemplate'],
    'apply_report_card_template'            => ['ReportCardController', 'applyTemplate'],
    'save_report_card_blocks_as_template'   => ['ReportCardController', 'saveBlocksAsTemplate'],
    'get_report_card_mantras'               => ['ReportCardController', 'getMantras'],
    'add_report_card_mantra'                => ['ReportCardController', 'addMantra'],
    'update_report_card_mantra'             => ['ReportCardController', 'updateMantra'],
    'delete_report_card_mantra'             => ['ReportCardController', 'deleteMantra'],
    'toggle_report_card_mantra_check'       => ['ReportCardController', 'toggleMantraCheck'],
    'add_report_card_ticker'                => ['ReportCardController', 'addTicker'],
    'update_report_card_ticker'             => ['ReportCardController', 'updateTicker'],
    'delete_report_card_ticker'             => ['ReportCardController', 'deleteTicker'],
    'upload_report_card_ticker_image'       => ['ReportCardController', 'uploadTickerImage'],
    'delete_report_card_ticker_image'       => ['ReportCardController', 'deleteTickerImage'],
    // Report Card AI Review
    'run_ai_review'          => ['ReportCardAiController', 'runReview'],
    'run_weekly_ai_review'   => ['ReportCardAiController', 'runWeeklyReview'],
    'get_ai_reviews'         => ['ReportCardAiController', 'getReviews'],
    'get_ai_review'          => ['ReportCardAiController', 'getReview'],
    'acknowledge_ai_finding' => ['ReportCardAiController', 'acknowledgeFinding'],
    'get_report_card_review' => ['ReportCardReviewController', 'run'],
    // Backtesting Chart (Phase 1a) — read-only, MySQL only, never calls Bybit
    'get_symbols'            => ['ChartController', 'getSymbols'],
    'get_candles'            => ['ChartController', 'getCandles'],
    // Backtesting Phase 1b (v3.20.0) — replay engine, challenge simulation, orders
    'get_backtest_sessions'  => ['BacktestController', 'getSessions'],
    'get_backtest_session'   => ['BacktestController', 'getSession'],
    'get_backtest_results'   => ['BacktestController', 'getResults'],
    'get_backtest_symbol_range' => ['BacktestController', 'getSymbolRange'],
    'create_backtest_session'=> ['BacktestController', 'createSession'],
    'get_backtest_candles'   => ['BacktestController', 'getCandles'],
    'backtest_advance'       => ['BacktestController', 'advance'],
    'backtest_rewind'        => ['BacktestController', 'rewind'],
    'backtest_place_order'   => ['BacktestController', 'placeOrder'],
    'backtest_cancel_order'  => ['BacktestController', 'cancelOrder'],
    'backtest_close_position'=> ['BacktestController', 'closePosition'],
    'delete_backtest_session'=> ['BacktestController', 'deleteSession'],
    // Backtesting drawing tools (v3.21.0) — pure CRUD, never read by the replay engine
    'get_backtest_drawings'   => ['BacktestDrawingController', 'getAll'],
    'add_backtest_drawing'    => ['BacktestDrawingController', 'add'],
    'update_backtest_drawing' => ['BacktestDrawingController', 'update'],
    'delete_backtest_drawing' => ['BacktestDrawingController', 'delete'],
    // Per-user, per-tool saved drawing defaults (v3.21.12) — "Save as default"/"Reset to default"
    'get_drawing_defaults'    => ['BacktestDrawingController', 'getDefaults'],
    'save_drawing_default'    => ['BacktestDrawingController', 'saveDefault'],
    'reset_drawing_default'   => ['BacktestDrawingController', 'resetDefault'],
    // Per-user FSA Gate 1 indicator settings (v3.25.0) — Inputs/Style/Visibility dialog
    'get_gate1_settings'      => ['Gate1SettingsController', 'get'],
    'save_gate1_settings'     => ['Gate1SettingsController', 'save'],
    // Super admin dashboard (v3.36.0) — every action gated by requireAdmin() in
    // AdminController's own constructor, not repeated per route line here.
    'get_admin_users'        => ['AdminController', 'getUsers'],
    'admin_approve_user'     => ['AdminController', 'approve'],
    'admin_reject_user'      => ['AdminController', 'reject'],
    'admin_suspend_user'     => ['AdminController', 'suspend'],
    'admin_reactivate_user'  => ['AdminController', 'reactivate'],
    'admin_resend_activation' => ['AdminController', 'resendActivation'],
    'get_admin_overview'     => ['AdminController', 'getOverview'],
    'get_admin_audit'        => ['AdminController', 'getAudit'],
    'admin_bulk_reject'      => ['AdminController', 'bulkReject'],
    'admin_delete_user'      => ['AdminController', 'deleteUser'],
    'admin_bulk_delete'      => ['AdminController', 'bulkDelete'],
    'admin_impersonate_start' => ['AdminController', 'impersonate'],
    'get_admin_me'           => ['AdminController', 'getMe'],
];

if (!isset($routes[$action])) {
    jsonError('Unknown action');
}

[$controllerName, $method] = $routes[$action];
require_once __DIR__ . "/controllers/{$controllerName}.php";
$controller = new $controllerName();
$controller->$method();
