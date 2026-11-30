<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ArticleCommentResource\Pages;
use App\Models\ArticleComment;
use App\Services\CricGemRewardService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ArticleCommentResource extends Resource
{
    protected static ?string $model = ArticleComment::class;

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';
    protected static ?string $navigationLabel = 'Article Comments';
    protected static ?string $navigationGroup = 'Editorial';
    protected static ?int $navigationSort = 2;

    public static function getNavigationBadge(): ?string
    {
        $flaggedCount = ArticleComment::where('status', ArticleComment::STATUS_FLAGGED)->count();
        if ($flaggedCount > 0) {
            return (string) $flaggedCount;
        }

        $todayCount = ArticleComment::where('created_at', '>=', now()->startOfDay())->count();

        return $todayCount > 0 ? (string) $todayCount : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return ArticleComment::where('status', ArticleComment::STATUS_FLAGGED)->exists()
            ? 'warning'
            : 'info';
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('status')
                    ->options([
                        ArticleComment::STATUS_APPROVED => 'Approved',
                        ArticleComment::STATUS_FLAGGED => 'Flagged',
                        ArticleComment::STATUS_HIDDEN => 'Hidden',
                    ])
                    ->required(),
                Forms\Components\Textarea::make('body')
                    ->required()
                    ->maxLength(1000)
                    ->rows(4)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('user.name')
                    ->label('User')
                    ->searchable(['name', 'captain_username', 'email'])
                    ->description(fn (ArticleComment $record): string => trim(
                        ($record->user?->captain_username ? "Captain {$record->user->captain_username} • " : '')
                        . ($record->user?->email ?? '')
                    ))
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('article.title')
                    ->label('Article')
                    ->searchable()
                    ->limit(40)
                    ->url(fn (ArticleComment $record): ?string => $record->article?->slug
                        ? route('news.show', ['article' => $record->article->slug])
                        : null, shouldOpenInNewTab: true)
                    ->color('amber'),

                Tables\Columns\TextColumn::make('body')
                    ->label('Comment')
                    ->searchable()
                    ->wrap()
                    ->limit(80)
                    ->tooltip(fn (ArticleComment $record): string => (string) $record->body),

                Tables\Columns\TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->getStateUsing(fn (ArticleComment $record): string => $record->parent_id === null ? 'Top-Level' : 'Reply')
                    ->color(fn (string $state): string => $state === 'Top-Level' ? 'info' : 'gray'),

                Tables\Columns\TextColumn::make('likes_count')
                    ->label('Likes')
                    ->sortable()
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('gems_awarded')
                    ->label('Gems')
                    ->badge()
                    ->formatStateUsing(fn (int $state): string => $state > 0 ? "+{$state} Gems" : '0')
                    ->color(fn (int $state): string => $state > 0 ? 'success' : 'gray'),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        ArticleComment::STATUS_APPROVED => 'success',
                        ArticleComment::STATUS_HIDDEN => 'danger',
                        ArticleComment::STATUS_FLAGGED => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => ucfirst($state)),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Posted')
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        ArticleComment::STATUS_APPROVED => 'Approved',
                        ArticleComment::STATUS_HIDDEN => 'Hidden',
                        ArticleComment::STATUS_FLAGGED => 'Flagged',
                    ]),
                Tables\Filters\SelectFilter::make('news_article_id')
                    ->label('Article')
                    ->relationship('article', 'title')
                    ->searchable()
                    ->preload(),
            ])
            ->actions([
                Tables\Actions\Action::make('hideComment')
                    ->label('Hide')
                    ->icon('heroicon-o-eye-slash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Hide Comment & Reverse CricGems')
                    ->modalDescription('This hides the comment from public view and automatically deducts any +10 CricGems awarded for it.')
                    ->visible(fn (ArticleComment $record): bool => $record->status !== ArticleComment::STATUS_HIDDEN)
                    ->action(function (ArticleComment $record): void {
                        $clawedBack = self::clawbackCommentGems($record, 'comment_hidden_clawback', 'Spam/hidden comment CricGems reversal');

                        $record->update([
                            'status' => ArticleComment::STATUS_HIDDEN,
                            'gems_awarded' => 0,
                        ]);

                        Notification::make()
                            ->title($clawedBack > 0
                                ? "Comment hidden & -{$clawedBack} CricGems clawed back"
                                : 'Comment hidden')
                            ->warning()
                            ->send();
                    }),

                Tables\Actions\Action::make('approveComment')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (ArticleComment $record): bool => $record->status !== ArticleComment::STATUS_APPROVED)
                    ->action(function (ArticleComment $record): void {
                        $record->update(['status' => ArticleComment::STATUS_APPROVED]);

                        Notification::make()
                            ->title('Comment approved & restored')
                            ->success()
                            ->send();
                    }),

                Tables\Actions\DeleteAction::make()
                    ->before(function (ArticleComment $record): void {
                        self::clawbackCommentWithChildren($record);
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->before(function (Collection $records): void {
                            foreach ($records as $record) {
                                self::clawbackCommentWithChildren($record);
                            }
                        }),
                ]),
            ]);
    }

    public static function clawbackCommentGems(ArticleComment $comment, string $type, string $description): int
    {
        $awarded = (int) $comment->gems_awarded;
        if ($awarded <= 0 || !$comment->user) {
            return 0;
        }

        $debited = app(CricGemRewardService::class)->debitGems(
            $comment->user,
            $awarded,
            $type,
            $description . ' (' . Str::limit((string) $comment->body, 40) . ')',
            [
                'reference_type' => ArticleComment::class,
                'reference_id' => $comment->id,
            ]
        );

        return $debited ? $awarded : 0;
    }

    protected static function clawbackCommentWithChildren(ArticleComment $record): void
    {
        DB::transaction(function () use ($record) {
            $fresh = ArticleComment::with(['user', 'allReplies.user'])->find($record->id);
            if (!$fresh) {
                return;
            }

            foreach ($fresh->allReplies as $child) {
                self::clawbackCommentGems($child, 'comment_deleted_clawback', 'Deleted reply CricGems reversal');
                $child->update(['gems_awarded' => 0]);
            }

            self::clawbackCommentGems($fresh, 'comment_deleted_clawback', 'Deleted comment CricGems reversal');
            $fresh->update(['gems_awarded' => 0]);
        });
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListArticleComments::route('/'),
        ];
    }
}
