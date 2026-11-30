<?php

namespace App\Livewire\Components;

use App\Models\ArticleComment;
use App\Models\ArticleCommentLike;
use App\Models\NewsArticle;
use App\Services\CricGemRewardService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class ArticleComments extends Component
{
    public const COMMENT_REWARD_GEMS = 10;
    public const MAX_REWARDED_COMMENTS_PER_DAY = 5;
    public const MAX_COMMENTS_PER_DAY = 15;

    public int $articleId;
    public string $newComment = '';
    public ?int $replyingToId = null;
    public ?string $replyingToName = null;
    public string $replyBody = '';
    public string $sortBy = 'newest';
    public ?string $feedbackError = null;
    public ?string $feedbackSuccess = null;

    public function setSortBy(string $sort): void
    {
        $this->sortBy = $sort === 'top' ? 'top' : 'newest';
    }

    public function postComment(CricGemRewardService $rewardService): void
    {
        $this->feedbackError = null;
        $this->feedbackSuccess = null;

        if (!Auth::check()) {
            $this->feedbackError = 'Please sign in with Google to post a comment and earn +10 CricGems.';
            return;
        }

        $cleanBody = $this->sanitizeAndValidateBody($this->newComment);
        if ($cleanBody === null) {
            return;
        }

        $user = Auth::user();
        if (!$this->checkDailyPostLimit($user->id)) {
            return;
        }

        $award = $this->isEligibleForGemReward($user->id) ? self::COMMENT_REWARD_GEMS : 0;

        $comment = ArticleComment::create([
            'news_article_id' => $this->articleId,
            'user_id' => $user->id,
            'parent_id' => null,
            'body' => $cleanBody,
            'status' => ArticleComment::STATUS_APPROVED,
            'likes_count' => 0,
            'gems_awarded' => $award,
        ]);

        if ($award > 0) {
            $rewardService->creditGems(
                $user,
                $award,
                'article_comment_reward',
                'Comment reward (+10 CricGems)',
                [
                    'reference_type' => ArticleComment::class,
                    'reference_id' => $comment->id,
                ]
            );
            $toastMsg = '💬 Comment posted! +10 CricGems earned!';
        } else {
            $toastMsg = '💬 Comment posted! (Daily +10 CricGems cap of 5/day reached)';
        }

        $this->newComment = '';
        $this->feedbackSuccess = $toastMsg;
        $this->dispatch('cricgems-toast', message: $toastMsg, gems: $award);
    }

    public function startReply(int $commentId): void
    {
        $this->feedbackError = null;
        $this->feedbackSuccess = null;

        if (!Auth::check()) {
            $this->feedbackError = 'Please sign in with Google to reply and earn +10 CricGems.';
            return;
        }

        $target = ArticleComment::with('user')
            ->where('id', $commentId)
            ->where('news_article_id', $this->articleId)
            ->where('status', ArticleComment::STATUS_APPROVED)
            ->first();

        if (!$target) {
            return;
        }

        // Flatten nested reply clicks to the top-level parent thread (2-level YouTube/Instagram style)
        $this->replyingToId = $target->parent_id ?: $target->id;
        $this->replyingToName = $target->user?->captainDisplayName() ?? 'Captain';
        $this->replyBody = '';
    }

    public function cancelReply(): void
    {
        $this->replyingToId = null;
        $this->replyingToName = null;
        $this->replyBody = '';
    }

    public function postReply(CricGemRewardService $rewardService): void
    {
        $this->feedbackError = null;
        $this->feedbackSuccess = null;

        if (!Auth::check()) {
            $this->feedbackError = 'Please sign in with Google to post a reply.';
            return;
        }

        if (!$this->replyingToId) {
            return;
        }

        $parent = ArticleComment::where('id', $this->replyingToId)
            ->where('news_article_id', $this->articleId)
            ->where('status', ArticleComment::STATUS_APPROVED)
            ->whereNull('parent_id')
            ->first();

        if (!$parent) {
            $this->cancelReply();
            return;
        }

        $cleanBody = $this->sanitizeAndValidateBody($this->replyBody);
        if ($cleanBody === null) {
            return;
        }

        $user = Auth::user();
        if (!$this->checkDailyPostLimit($user->id)) {
            return;
        }

        $award = $this->isEligibleForGemReward($user->id) ? self::COMMENT_REWARD_GEMS : 0;

        $reply = ArticleComment::create([
            'news_article_id' => $this->articleId,
            'user_id' => $user->id,
            'parent_id' => $parent->id,
            'body' => $cleanBody,
            'status' => ArticleComment::STATUS_APPROVED,
            'likes_count' => 0,
            'gems_awarded' => $award,
        ]);

        if ($award > 0) {
            $rewardService->creditGems(
                $user,
                $award,
                'article_comment_reward',
                'Reply comment reward (+10 CricGems)',
                [
                    'reference_type' => ArticleComment::class,
                    'reference_id' => $reply->id,
                ]
            );
            $toastMsg = '💬 Reply posted! +10 CricGems earned!';
        } else {
            $toastMsg = '💬 Reply posted! (Daily +10 CricGems cap of 5/day reached)';
        }

        $this->cancelReply();
        $this->feedbackSuccess = $toastMsg;
        $this->dispatch('cricgems-toast', message: $toastMsg, gems: $award);
    }

    public function toggleLike(int $commentId): void
    {
        $this->feedbackError = null;

        if (!Auth::check()) {
            $this->feedbackError = 'Please sign in with Google to like comments.';
            return;
        }

        $userId = (int) Auth::id();

        DB::transaction(function () use ($commentId, $userId) {
            $comment = ArticleComment::where('id', $commentId)
                ->where('news_article_id', $this->articleId)
                ->where('status', ArticleComment::STATUS_APPROVED)
                ->lockForUpdate()
                ->first();

            if (!$comment) {
                return;
            }

            $existing = ArticleCommentLike::where('article_comment_id', $comment->id)
                ->where('user_id', $userId)
                ->first();

            if ($existing) {
                $existing->delete();
                if ((int) $comment->likes_count > 0) {
                    $comment->decrement('likes_count');
                }
            } else {
                ArticleCommentLike::create([
                    'article_comment_id' => $comment->id,
                    'user_id' => $userId,
                ]);
                $comment->increment('likes_count');
            }
        });
    }

    public function deleteOwnComment(int $commentId, CricGemRewardService $rewardService): void
    {
        $this->feedbackError = null;
        $this->feedbackSuccess = null;

        if (!Auth::check()) {
            return;
        }

        $user = Auth::user();
        $comment = ArticleComment::where('id', $commentId)
            ->where('news_article_id', $this->articleId)
            ->where('user_id', $user->id)
            ->first();

        if (!$comment) {
            return;
        }

        DB::transaction(function () use ($comment, $user, $rewardService) {
            // Claw back any CricGems awarded to this comment (and any nested replies owned by the same user if deleting parent)
            if ((int) $comment->gems_awarded > 0) {
                $rewardService->debitGems(
                    $user,
                    (int) $comment->gems_awarded,
                    'comment_deleted_clawback',
                    'Deleted comment CricGems reversal',
                    [
                        'reference_type' => ArticleComment::class,
                        'reference_id' => $comment->id,
                    ]
                );
            }

            $comment->delete();
        });

        if ($this->replyingToId === $commentId) {
            $this->cancelReply();
        }

        $this->feedbackSuccess = 'Comment deleted.';
    }

    protected function sanitizeAndValidateBody(string $raw): ?string
    {
        $stripped = trim(preg_replace('/\s+/', ' ', strip_tags($raw)));

        if (mb_strlen($stripped) < 10) {
            $this->feedbackError = 'Comment must be at least 10 characters long.';
            return null;
        }

        if (mb_strlen($stripped) > 1000) {
            $this->feedbackError = 'Comment cannot exceed 1000 characters.';
            return null;
        }

        if (preg_match('/(https?:\/\/|www\.|[a-z0-9-]+\.(com|in|net|org|io|xyz|tk|me|co|info|biz)\b)/i', $stripped)) {
            $this->feedbackError = 'Links and URLs are not permitted in comments.';
            return null;
        }

        return $stripped;
    }

    protected function checkDailyPostLimit(int $userId): bool
    {
        $count24h = ArticleComment::where('user_id', $userId)
            ->where('created_at', '>=', now()->subDay())
            ->count();

        if ($count24h >= self::MAX_COMMENTS_PER_DAY) {
            $this->feedbackError = 'Daily comment limit reached (15 comments per 24 hours). Please try again later.';
            return false;
        }

        return true;
    }

    protected function isEligibleForGemReward(int $userId): bool
    {
        $rewardedCount24h = ArticleComment::where('user_id', $userId)
            ->where('gems_awarded', '>', 0)
            ->where('created_at', '>=', now()->subDay())
            ->count();

        return $rewardedCount24h < self::MAX_REWARDED_COMMENTS_PER_DAY;
    }

    public function render()
    {
        $topQuery = ArticleComment::with([
            'user',
            'replies.user',
        ])
            ->where('news_article_id', $this->articleId)
            ->whereNull('parent_id')
            ->where('status', ArticleComment::STATUS_APPROVED);

        if ($this->sortBy === 'top') {
            $topQuery->orderByDesc('likes_count')->latest('id');
        } else {
            $topQuery->latest('id');
        }

        $comments = $topQuery->get();

        $totalCount = ArticleComment::where('news_article_id', $this->articleId)
            ->where('status', ArticleComment::STATUS_APPROVED)
            ->count();

        $allCommentIds = [];
        $userIds = [];
        foreach ($comments as $c) {
            $allCommentIds[] = $c->id;
            $userIds[] = $c->user_id;
            foreach ($c->replies as $r) {
                $allCommentIds[] = $r->id;
                $userIds[] = $r->user_id;
            }
        }
        $userIds = array_values(array_unique(array_filter($userIds)));

        $likedMap = [];
        if (Auth::check() && !empty($allCommentIds)) {
            $likedMap = ArticleCommentLike::where('user_id', Auth::id())
                ->whereIn('article_comment_id', $allCommentIds)
                ->pluck('article_comment_id')
                ->flip()
                ->all();
        }

        $contributorUserIds = !empty($userIds)
            ? NewsArticle::where('is_guest_post', true)
                ->where('status', 'published')
                ->whereIn('user_id', $userIds)
                ->pluck('user_id')
                ->flip()
                ->all()
            : [];

        $remainingDailyRewards = 0;
        if (Auth::check()) {
            $used = ArticleComment::where('user_id', Auth::id())
                ->where('gems_awarded', '>', 0)
                ->where('created_at', '>=', now()->subDay())
                ->count();
            $remainingDailyRewards = max(0, self::MAX_REWARDED_COMMENTS_PER_DAY - $used);
        }

        return view('livewire.components.article-comments', [
            'comments' => $comments,
            'totalCount' => $totalCount,
            'likedMap' => $likedMap,
            'contributorUserIds' => $contributorUserIds,
            'remainingDailyRewards' => $remainingDailyRewards,
            'currentUser' => Auth::user(),
        ]);
    }
}
