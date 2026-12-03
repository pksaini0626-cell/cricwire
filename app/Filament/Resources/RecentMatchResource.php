<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RecentMatchResource\Pages;
use App\Models\FinishedMatch;
use App\Services\News\MatchReportGeneratorService;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RecentMatchResource extends Resource
{
    protected static ?string $model = FinishedMatch::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';
    protected static ?string $navigationLabel = 'Recent Matches';
    protected static ?string $modelLabel = 'Recent Match';
    protected static ?string $pluralModelLabel = 'Recent Matches';
    protected static ?string $navigationGroup = 'Cricket Management';
    protected static ?int $navigationSort = 3;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('reportArticle')
            ->orderByDesc('fetched_at')
            ->orderByDesc('id');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('match_title')
                    ->label('Match')
                    ->searchable()
                    ->weight('bold')
                    ->wrap(),

                Tables\Columns\TextColumn::make('series_name')
                    ->label('Series')
                    ->searchable()
                    ->limit(35)
                    ->wrap(),

                Tables\Columns\TextColumn::make('fetched_at')
                    ->label('Date / Time (IST)')
                    ->dateTime('d M Y, h:i A')
                    ->timezone('Asia/Kolkata')
                    ->sortable(),

                Tables\Columns\TextColumn::make('result_text')
                    ->label('Result Summary')
                    ->limit(45)
                    ->wrap(),

                Tables\Columns\TextColumn::make('report_status')
                    ->label('Report Status')
                    ->badge()
                    ->getStateUsing(function (FinishedMatch $record): string {
                        $article = $record->reportArticle;
                        if (!$article) {
                            return 'Not Generated';
                        }
                        return $article->status === 'published' ? 'Published' : 'Draft Exists';
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Published' => 'success',
                        'Draft Exists' => 'warning',
                        default => 'gray',
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('generate_report')
                    ->label('Generate Report')
                    ->icon('heroicon-o-sparkles')
                    ->color('primary')
                    ->visible(fn (FinishedMatch $record): bool => $record->reportArticle === null)
                    ->action(function (FinishedMatch $record) {
                        $article = app(MatchReportGeneratorService::class)
                            ->generateDraftForMatch($record, auth()->id());

                        Notification::make()
                            ->title('Match Report Draft & Banner Generated')
                            ->body('Review, edit, and publish when ready.')
                            ->success()
                            ->send();

                        return redirect(NewsArticleResource::getUrl('edit', ['record' => $article]));
                    }),

                Tables\Actions\Action::make('edit_report')
                    ->label('Edit Report')
                    ->icon('heroicon-o-pencil-square')
                    ->color('warning')
                    ->visible(fn (FinishedMatch $record): bool => $record->reportArticle !== null)
                    ->url(fn (FinishedMatch $record): string => NewsArticleResource::getUrl('edit', ['record' => $record->reportArticle])),

                Tables\Actions\Action::make('view_post')
                    ->label('View Post')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('success')
                    ->visible(fn (FinishedMatch $record): bool => $record->reportArticle?->status === 'published')
                    ->url(fn (FinishedMatch $record): string => route('news.show', $record->reportArticle))
                    ->openUrlInNewTab(),
            ])
            ->defaultPaginationPageOption(25);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRecentMatches::route('/'),
        ];
    }
}
