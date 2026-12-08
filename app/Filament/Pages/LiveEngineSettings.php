<?php

namespace App\Filament\Pages;

use App\Services\Cricket\CricketLiveApiService;
use App\Support\LiveEngineConfig;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class LiveEngineSettings extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-bolt';
    protected static ?string $navigationLabel = 'System & App Settings';
    protected static ?string $navigationGroup = 'System';
    protected static ?int $navigationSort = 99;

    protected static string $view = 'filament.pages.live-engine-settings';

    public ?array $data = [];

    protected function getHeaderActions(): array
    {
        $isPollingEnabled = LiveEngineConfig::isEnabled();

        return [
            Action::make('toggleLivePolling')
                ->label($isPollingEnabled ? 'Pause Live Polling' : 'Resume Live Polling')
                ->icon($isPollingEnabled ? 'heroicon-o-pause-circle' : 'heroicon-o-play-circle')
                ->color($isPollingEnabled ? 'danger' : 'success')
                ->requiresConfirmation()
                ->modalHeading($isPollingEnabled ? 'Pause Live Polling?' : 'Resume Live Polling?')
                ->modalDescription(
                    $isPollingEnabled
                        ? 'This will immediately stop background live score polling and static syncs so no upstream API calls are made until resumed.'
                        : 'This will re-enable background live score polling and resume upstream API calls.'
                )
                ->action(function () {
                    $newState = ! LiveEngineConfig::isEnabled();
                    LiveEngineConfig::set('live_engine_enabled', $newState);
                    $this->data['live_engine_enabled'] = $newState;

                    Notification::make()
                        ->title($newState ? 'Live polling resumed.' : 'Live polling paused — API calls stopped.')
                        ->{$newState ? 'success' : 'warning'}()
                        ->send();
                }),

            Action::make('forceOnTwoHours')
                ->label(LiveEngineConfig::isForceOnActive() ? 'Force ON Active (2h)' : 'Force ON for next 2 hours')
                ->icon('heroicon-o-fire')
                ->color(LiveEngineConfig::isForceOnActive() ? 'success' : 'primary')
                ->action(function () {
                    $until = LiveEngineConfig::activateForceOn(2);
                    Notification::make()
                        ->title('Force ON activated until ' . $until->format('H:i') . ' IST')
                        ->success()
                        ->send();
                }),

            Action::make('syncIccRankings')
                ->label('Sync ICC Rankings Now')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Sync ICC Cricket Rankings to Redis')
                ->modalDescription('Fetches all 12 ICC Ranking tables (batting, bowling, allrounder, teams across T20, ODI, Test) into Redis (12 API calls).')
                ->action(function (CricketLiveApiService $apiService) {
                    $result = $apiService->syncIccRankingsToRedis();
                    $syncedCount = count($result['synced'] ?? []);
                    $failedCount = count($result['failed'] ?? []);

                    if ($syncedCount > 0 && $failedCount === 0) {
                        Notification::make()
                            ->title("ICC Rankings Synced ({$syncedCount}/12 tables cached in Redis)")
                            ->success()
                            ->send();
                    } elseif ($syncedCount > 0) {
                        Notification::make()
                            ->title("Partial ICC Rankings Sync: {$syncedCount} synced, {$failedCount} failed")
                            ->warning()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('ICC Rankings sync failed or halted by quota protection.')
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    public function mount(): void
    {
        LiveEngineConfig::ensurePollerDefaults();

        $this->form->fill([
            'live_engine_enabled' => LiveEngineConfig::isEnabled(),
            'single_live_poll_interval' => LiveEngineConfig::singleLiveIntervalSeconds(),
            'idle_check_interval_minutes' => LiveEngineConfig::idleCheckIntervalMinutes(),
            'poller_schedule_enabled' => LiveEngineConfig::isScheduleEnabled(),
            'poller_off_start' => LiveEngineConfig::scheduleOffStart(),
            'poller_off_end' => LiveEngineConfig::scheduleOffEnd(),
            'poller_off_mode' => LiveEngineConfig::scheduleOffMode(),
            'poller_schedule_days' => LiveEngineConfig::scheduleDays(),
            'show_market_rates_and_session' => LiveEngineConfig::isMarketRatesEnabled(),

            // Social media links & toggles
            'social_telegram_url' => LiveEngineConfig::get('social_telegram_url', 'https://t.me/cricwireofficial'),
            'social_telegram_enabled' => filter_var(LiveEngineConfig::get('social_telegram_enabled', '1'), FILTER_VALIDATE_BOOLEAN),

            'social_instagram_url' => LiveEngineConfig::get('social_instagram_url', 'https://instagram.com/cricwire.in'),
            'social_instagram_enabled' => filter_var(LiveEngineConfig::get('social_instagram_enabled', '0'), FILTER_VALIDATE_BOOLEAN),

            'social_twitter_url' => LiveEngineConfig::get('social_twitter_url', 'https://x.com/cricwire'),
            'social_twitter_enabled' => filter_var(LiveEngineConfig::get('social_twitter_enabled', '0'), FILTER_VALIDATE_BOOLEAN),

            'social_youtube_url' => LiveEngineConfig::get('social_youtube_url', 'https://www.youtube.com/@cricwire.official'),
            'social_youtube_enabled' => filter_var(LiveEngineConfig::get('social_youtube_enabled', '0'), FILTER_VALIDATE_BOOLEAN),

            'social_facebook_url' => LiveEngineConfig::get('social_facebook_url', 'https://facebook.com/cricwire'),
            'social_facebook_enabled' => filter_var(LiveEngineConfig::get('social_facebook_enabled', '0'), FILTER_VALIDATE_BOOLEAN),

            // Google Analytics 4
            'ga4_measurement_id' => LiveEngineConfig::get('ga4_measurement_id', ''),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('App Store Review & Safety Controls')
                    ->description('Instantly hide/show market rates, match odds, and session metrics for Google Play Store compliance.')
                    ->schema([
                        Toggle::make('show_market_rates_and_session')
                            ->label('Show Market Rates & Session Odds')
                            ->helperText('Safe-Mode Review Toggle: When turned OFF, all market rates and session boxes are completely removed from the DOM so app store reviewers see zero odds content.')
                            ->default(true),
                    ]),

                Section::make('Google Analytics 4 (GA4) Tracking')
                    ->description('Configure your Google Analytics 4 Measurement ID to automatically inject gtag.js on public pages.')
                    ->schema([
                        TextInput::make('ga4_measurement_id')
                            ->label('GA4 Measurement ID')
                            ->placeholder('G-XXXXXXXXXX')
                            ->helperText('Enter your GA4 Measurement ID (e.g. G-XXXXXXXXXX). Leave empty to disable Google Analytics.')
                            ->maxLength(32)
                            ->nullable()
                            ->regex('/^G-[A-Za-z0-9]+$/')
                            ->validationMessages([
                                'regex' => 'GA4 Measurement ID must match format G-XXXXXXXXXX.',
                            ]),
                    ]),

                Section::make('Social Media Links & Follow Us')
                    ->description('Configure official social channels shown on the /more user hub. Only enabled channels with valid URLs are displayed.')
                    ->schema([
                        TextInput::make('social_telegram_url')
                            ->label('Telegram Channel URL')
                            ->url()
                            ->placeholder('https://t.me/cricwire'),
                        Toggle::make('social_telegram_enabled')
                            ->label('Enable Telegram Link')
                            ->default(true),

                        TextInput::make('social_instagram_url')
                            ->label('Instagram URL')
                            ->url()
                            ->placeholder('https://instagram.com/...'),
                        Toggle::make('social_instagram_enabled')
                            ->label('Enable Instagram Link')
                            ->default(false),

                        TextInput::make('social_twitter_url')
                            ->label('X (Twitter) URL')
                            ->url()
                            ->placeholder('https://x.com/...'),
                        Toggle::make('social_twitter_enabled')
                            ->label('Enable X Link')
                            ->default(false),

                        TextInput::make('social_youtube_url')
                            ->label('YouTube Channel URL')
                            ->url()
                            ->placeholder('https://youtube.com/@...'),
                        Toggle::make('social_youtube_enabled')
                            ->label('Enable YouTube Link')
                            ->default(false),

                        TextInput::make('social_facebook_url')
                            ->label('Facebook Page URL')
                            ->url()
                            ->placeholder('https://facebook.com/...'),
                        Toggle::make('social_facebook_enabled')
                            ->label('Enable Facebook Link')
                            ->default(false),
                    ])->columns(2),

                Section::make('Live Poller Control')
                    ->description('Single global bulk API polling control with daily IST schedule and automatic on-demand wake.')
                    ->schema([
                        Toggle::make('live_engine_enabled')
                            ->label('Master Switch')
                            ->helperText('When OFF, worker enters IDLE mode (1 heartbeat call/hour) and wakes automatically if any user opens a match.')
                            ->default(true),

                        Placeholder::make('poller_timezone')
                            ->label('Timezone')
                            ->content('Asia/Kolkata (IST) — Fixed'),

                        TextInput::make('single_live_poll_interval')
                            ->label('Single Live Poll Interval (Seconds)')
                            ->helperText('Live match hone par bulk API kitne sec me hit hogi. Single value for all matches.')
                            ->numeric()
                            ->minValue(3)
                            ->maxValue(300)
                            ->default(10)
                            ->required(),

                        TextInput::make('idle_check_interval_minutes')
                            ->label('Idle Check Interval (Minutes)')
                            ->helperText('Koi live match na ho to kitni der me 1 check call hogi.')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(1440)
                            ->default(15)
                            ->required(),

                        Toggle::make('poller_schedule_enabled')
                            ->label('Enable Daily Schedule (Auto OFF / ON)')
                            ->default(true)
                            ->columnSpanFull(),

                        TimePicker::make('poller_off_start')
                            ->label('Daily OFF Start Time (IST)')
                            ->seconds(false)
                            ->default('00:00')
                            ->required(),

                        TimePicker::make('poller_off_end')
                            ->label('Daily OFF End Time (IST)')
                            ->seconds(false)
                            ->default('09:00')
                            ->required(),

                        Select::make('poller_off_mode')
                            ->label('OFF Mode')
                            ->options([
                                'full_off' => 'Full OFF - No API call at all',
                                'idle' => 'Idle - 1 call per hour only',
                            ])
                            ->default('idle')
                            ->required(),

                        CheckboxList::make('poller_schedule_days')
                            ->label('Apply on Days')
                            ->options([
                                'mon' => 'Mon',
                                'tue' => 'Tue',
                                'wed' => 'Wed',
                                'thu' => 'Thu',
                                'fri' => 'Fri',
                                'sat' => 'Sat',
                                'sun' => 'Sun',
                            ])
                            ->columns(7)
                            ->default(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'])
                            ->columnSpanFull(),
                    ])->columns(2),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();

        LiveEngineConfig::set('live_engine_enabled', (bool) ($state['live_engine_enabled'] ?? true));
        LiveEngineConfig::set('single_live_poll_interval', (int) ($state['single_live_poll_interval'] ?? 10));
        LiveEngineConfig::set('idle_check_interval_minutes', (int) ($state['idle_check_interval_minutes'] ?? 15));
        LiveEngineConfig::set('poller_schedule_enabled', (bool) ($state['poller_schedule_enabled'] ?? true));
        LiveEngineConfig::set('poller_off_start', substr((string) ($state['poller_off_start'] ?? '00:00'), 0, 5));
        LiveEngineConfig::set('poller_off_end', substr((string) ($state['poller_off_end'] ?? '09:00'), 0, 5));
        LiveEngineConfig::set('poller_off_mode', (string) ($state['poller_off_mode'] ?? 'idle'));
        LiveEngineConfig::set('poller_schedule_days', json_encode(array_values($state['poller_schedule_days'] ?? ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'])));
        LiveEngineConfig::set('show_market_rates_and_session', (bool) ($state['show_market_rates_and_session'] ?? true));

        LiveEngineConfig::set('social_telegram_url', (string) ($state['social_telegram_url'] ?? ''));
        LiveEngineConfig::set('social_telegram_enabled', (bool) ($state['social_telegram_enabled'] ?? false));

        LiveEngineConfig::set('social_instagram_url', (string) ($state['social_instagram_url'] ?? ''));
        LiveEngineConfig::set('social_instagram_enabled', (bool) ($state['social_instagram_enabled'] ?? false));

        LiveEngineConfig::set('social_twitter_url', (string) ($state['social_twitter_url'] ?? ''));
        LiveEngineConfig::set('social_twitter_enabled', (bool) ($state['social_twitter_enabled'] ?? false));

        LiveEngineConfig::set('social_youtube_url', (string) ($state['social_youtube_url'] ?? ''));
        LiveEngineConfig::set('social_youtube_enabled', (bool) ($state['social_youtube_enabled'] ?? false));

        LiveEngineConfig::set('social_facebook_url', (string) ($state['social_facebook_url'] ?? ''));
        LiveEngineConfig::set('social_facebook_enabled', (bool) ($state['social_facebook_enabled'] ?? false));

        LiveEngineConfig::set('ga4_measurement_id', strtoupper(trim((string) ($state['ga4_measurement_id'] ?? ''))));

        Notification::make()
            ->title('System, Social & App Settings updated successfully.')
            ->success()
            ->send();
    }
}
