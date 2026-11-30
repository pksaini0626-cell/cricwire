<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ArticleComment extends Model
{
    use HasFactory;

    public const STATUS_APPROVED = 'approved';
    public const STATUS_HIDDEN = 'hidden';
    public const STATUS_FLAGGED = 'flagged';

    protected $fillable = [
        'news_article_id',
        'user_id',
        'parent_id',
        'body',
        'status',
        'likes_count',
        'gems_awarded',
    ];

    protected function casts(): array
    {
        return [
            'likes_count' => 'integer',
            'gems_awarded' => 'integer',
        ];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(NewsArticle::class, 'news_article_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(ArticleComment::class, 'parent_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(ArticleComment::class, 'parent_id')
            ->where('status', self::STATUS_APPROVED)
            ->oldest();
    }

    public function allReplies(): HasMany
    {
        return $this->hasMany(ArticleComment::class, 'parent_id');
    }

    public function likes(): HasMany
    {
        return $this->hasMany(ArticleCommentLike::class, 'article_comment_id');
    }
}
