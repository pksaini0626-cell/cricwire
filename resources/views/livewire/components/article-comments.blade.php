<section
    id="fan-discussion"
    class="p-5 sm:p-6 rounded-2xl bg-slate-900/90 border border-slate-800 shadow-xl space-y-5"
    x-data="{
        toastVisible: false,
        toastMessage: '',
        toastTimer: null,
        showToast(msg) {
            this.toastMessage = msg;
            this.toastVisible = true;
            clearTimeout(this.toastTimer);
            this.toastTimer = setTimeout(() => { this.toastVisible = false; }, 4500);
        }
    }"
    x-on:cricgems-toast.window="showToast($event.detail.message)"
>
    <!-- Floating CricGems Reward Toast -->
    <div
        x-show="toastVisible"
        x-cloak
        x-transition
        class="fixed bottom-20 md:bottom-6 right-4 z-50 max-w-sm px-4 py-3 rounded-2xl bg-gradient-to-r from-slate-900 via-emerald-950 to-slate-900 border border-emerald-400/60 shadow-2xl shadow-emerald-500/20 flex items-center gap-2.5 text-xs font-bold text-emerald-200"
    >
        <span class="text-base">💎</span>
        <span x-text="toastMessage"></span>
    </div>

    <!-- Header Bar -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pb-4 border-b border-slate-800">
        <div class="flex items-center flex-wrap gap-2.5">
            <h2 class="text-base sm:text-lg font-black text-white flex items-center gap-2">
                <span>💬</span>
                <span>Fan Discussion ({{ $totalCount }})</span>
            </h2>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-black bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                💎 +10 CricGems per comment
            </span>
        </div>

        <div class="inline-flex rounded-xl bg-slate-950 p-1 border border-slate-800 self-start sm:self-auto">
            <button
                type="button"
                wire:click="setSortBy('newest')"
                class="px-3 py-1 rounded-lg text-xs font-bold transition {{ $sortBy === 'newest' ? 'bg-amber-400 text-slate-950' : 'text-slate-400 hover:text-white' }}"
            >
                Newest
            </button>
            <button
                type="button"
                wire:click="setSortBy('top')"
                class="px-3 py-1 rounded-lg text-xs font-bold transition {{ $sortBy === 'top' ? 'bg-amber-400 text-slate-950' : 'text-slate-400 hover:text-white' }}"
            >
                Top Liked
            </button>
        </div>
    </div>

    <!-- Alerts -->
    @if($feedbackError)
        <div class="p-3 rounded-xl bg-rose-500/15 border border-rose-500/40 text-rose-200 text-xs font-bold">
            ⚠️ {{ $feedbackError }}
        </div>
    @endif
    @if($feedbackSuccess)
        <div class="p-3 rounded-xl bg-emerald-500/15 border border-emerald-500/40 text-emerald-200 text-xs font-bold">
            {{ $feedbackSuccess }}
        </div>
    @endif

    <!-- Comment Composer Box -->
    @auth
        <form wire:submit="postComment" class="rounded-2xl bg-slate-950/90 border border-slate-800 p-4 space-y-3">
            <div class="flex items-center justify-between gap-2">
                <div class="flex items-center gap-2.5 min-w-0">
                    <x-user-avatar :user="$currentUser" size="sm" />
                    <div class="min-w-0">
                        <div class="text-xs font-black text-white truncate">
                            {{ $currentUser?->captain_username ? $currentUser->captainTitle() : ($currentUser?->name ?? 'Cricket Fan') }}
                        </div>
                        <div class="text-[10px] text-slate-400">
                            {{ $remainingDailyRewards }}/5 rewarded comments left today (+50 💎 max/day)
                        </div>
                    </div>
                </div>
                <span class="text-[11px] font-mono text-emerald-300 font-bold shrink-0">
                    💎 {{ number_format((int) ($currentUser?->cric_gems ?? 0)) }}
                </span>
            </div>

            <textarea
                wire:model.live="newComment"
                rows="3"
                maxlength="1000"
                placeholder="Share your cricket take & earn +10 CricGems..."
                class="w-full bg-slate-900 border border-slate-700 focus:border-amber-400 rounded-xl p-3 text-xs sm:text-sm text-slate-100 placeholder-slate-500 focus:outline-none focus:ring-1 focus:ring-amber-400/40 transition"
            ></textarea>

            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                <div class="flex items-center gap-3 text-[11px] text-slate-400">
                    <span class="font-mono {{ mb_strlen(trim($newComment)) >= 10 ? 'text-emerald-400' : 'text-slate-400' }}">
                        {{ mb_strlen(trim($newComment)) }} / 1000 chars (min 10)
                    </span>
                    <span class="hidden sm:inline text-slate-600">•</span>
                    <span class="hidden sm:inline text-slate-500">No links or spam allowed</span>
                </div>

                <button
                    type="submit"
                    wire:loading.attr="disabled"
                    wire:target="postComment"
                    class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl bg-amber-400 hover:bg-amber-300 disabled:opacity-50 text-slate-950 text-xs font-black uppercase tracking-wider shadow-lg shadow-amber-500/20 transition active:scale-95"
                >
                    <svg wire:loading wire:target="postComment" class="w-3.5 h-3.5 animate-spin" viewBox="0 0 24 24" fill="none">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                    </svg>
                    <span wire:loading.remove wire:target="postComment">Post Comment</span>
                    <span wire:loading wire:target="postComment">Posting...</span>
                </button>
            </div>
        </form>
    @else
        <div class="rounded-2xl bg-slate-950/90 border border-amber-500/30 p-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div class="space-y-1">
                <div class="text-xs sm:text-sm font-black text-white">
                    💬 Join the Cricwire Fan Discussion
                </div>
                <p class="text-xs text-slate-400">
                    Sign in with Google to comment, reply, like takes, and earn <strong class="text-emerald-300">+10 CricGems</strong> per comment!
                </p>
            </div>
            <a
                href="{{ route('auth.google', ['intended' => parse_url(url()->current(), PHP_URL_PATH) ?: '/cricket-news']) }}"
                class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl bg-amber-400 hover:bg-amber-300 text-slate-950 text-xs font-black uppercase tracking-wider shadow-lg shadow-amber-500/20 shrink-0 transition"
            >
                <span>Login with Google to Join Discussion &amp; Earn +10 CricGems</span>
            </a>
        </div>
    @endauth

    <!-- Social Thread List -->
    <div class="space-y-4">
        @forelse($comments as $comment)
            @php
                $commentAuthor = $comment->user;
                $authorLabel = $commentAuthor?->captain_username
                    ? $commentAuthor->captainTitle()
                    : ($commentAuthor?->name ?? 'Cricket Fan');
                $isLiked = isset($likedMap[$comment->id]);
                $isContributor = $commentAuthor && isset($contributorUserIds[$commentAuthor->id]);
                $isOwner = $currentUser && (int) $currentUser->id === (int) $comment->user_id;
            @endphp

            <div class="rounded-2xl bg-slate-950/80 border border-slate-800 p-4 space-y-3" wire:key="comment-{{ $comment->id }}">
                <!-- Top-Level Comment Header -->
                <div class="flex items-start justify-between gap-3">
                    <div class="flex items-center gap-2.5 min-w-0">
                        <x-user-avatar :user="$commentAuthor" size="sm" />
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="text-xs sm:text-sm font-black text-white truncate">{{ $authorLabel }}</span>
                                @if($isContributor)
                                    <span class="px-1.5 py-0.5 rounded bg-emerald-500/15 border border-emerald-500/30 text-emerald-300 text-[9px] font-black uppercase tracking-wider">
                                        Contributor
                                    </span>
                                @endif
                            </div>
                            <span class="text-[10px] text-slate-500 font-mono">
                                {{ $comment->created_at?->diffForHumans() }}
                            </span>
                        </div>
                    </div>

                    @if($isOwner)
                        <button
                            type="button"
                            wire:click="deleteOwnComment({{ $comment->id }})"
                            wire:confirm="Delete your comment? Any +10 CricGems awarded for it will be reversed."
                            class="text-[11px] font-bold text-slate-500 hover:text-rose-400 transition px-2 py-1 rounded-lg hover:bg-rose-500/10"
                            title="Delete comment"
                        >
                            🗑️ Delete
                        </button>
                    @endif
                </div>

                <!-- Comment Body -->
                <p class="text-xs sm:text-sm text-slate-200 leading-relaxed whitespace-pre-line break-words">
                    {{ $comment->body }}
                </p>

                <!-- Action Bar: Like & Reply -->
                <div class="flex items-center gap-3 pt-1">
                    <button
                        type="button"
                        wire:click="toggleLike({{ $comment->id }})"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border text-xs font-bold transition {{ $isLiked ? 'bg-rose-500/15 border-rose-500/40 text-rose-400' : 'bg-slate-900 border-slate-800 text-slate-400 hover:text-rose-300 hover:border-slate-700' }}"
                    >
                        <span>{{ $isLiked ? '❤️' : '🤍' }}</span>
                        <span class="font-mono">{{ (int) $comment->likes_count }}</span>
                    </button>

                    <button
                        type="button"
                        wire:click="startReply({{ $comment->id }})"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-900 border border-slate-800 hover:border-amber-400/40 text-slate-400 hover:text-amber-300 text-xs font-bold transition"
                    >
                        <span>↩️</span>
                        <span>Reply</span>
                    </button>
                </div>

                <!-- Inline Reply Composer -->
                @if($replyingToId === $comment->id)
                    <form wire:submit="postReply" class="mt-2 ml-4 sm:ml-8 p-3 rounded-xl bg-slate-900 border border-amber-500/30 space-y-2.5">
                        <div class="flex items-center justify-between text-[11px] text-amber-300 font-bold">
                            <span>Replying to {{ $replyingToName ?? $authorLabel }}</span>
                            <button type="button" wire:click="cancelReply" class="text-slate-400 hover:text-white">✕ Cancel</button>
                        </div>
                        <textarea
                            wire:model.live="replyBody"
                            rows="2"
                            maxlength="1000"
                            placeholder="Write your reply (min 10 chars) & earn +10 CricGems..."
                            class="w-full bg-slate-950 border border-slate-700 focus:border-amber-400 rounded-xl p-2.5 text-xs text-slate-100 placeholder-slate-500 focus:outline-none"
                        ></textarea>
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[10px] font-mono text-slate-400">{{ mb_strlen(trim($replyBody)) }} / 1000</span>
                            <button
                                type="submit"
                                wire:loading.attr="disabled"
                                wire:target="postReply"
                                class="px-4 py-1.5 rounded-lg bg-amber-400 hover:bg-amber-300 text-slate-950 text-[11px] font-black uppercase tracking-wider transition"
                            >
                                Post Reply
                            </button>
                        </div>
                    </form>
                @endif

                <!-- Indented Replies Thread -->
                @if($comment->replies->isNotEmpty())
                    <div class="ml-6 sm:ml-10 border-l-2 border-slate-800 pl-4 space-y-3 pt-1">
                        @foreach($comment->replies as $reply)
                            @php
                                $replyAuthor = $reply->user;
                                $replyLabel = $replyAuthor?->captain_username
                                    ? $replyAuthor->captainTitle()
                                    : ($replyAuthor?->name ?? 'Cricket Fan');
                                $replyLiked = isset($likedMap[$reply->id]);
                                $replyContributor = $replyAuthor && isset($contributorUserIds[$replyAuthor->id]);
                                $replyOwner = $currentUser && (int) $currentUser->id === (int) $reply->user_id;
                            @endphp
                            <div class="p-3 rounded-xl bg-slate-900/80 border border-slate-800/80 space-y-2" wire:key="reply-{{ $reply->id }}">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <x-user-avatar :user="$replyAuthor" size="sm" />
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-1.5 flex-wrap">
                                                <span class="text-xs font-black text-white truncate">{{ $replyLabel }}</span>
                                                @if($replyContributor)
                                                    <span class="px-1.5 py-0.5 rounded bg-emerald-500/15 border border-emerald-500/30 text-emerald-300 text-[9px] font-black uppercase">
                                                        Contributor
                                                    </span>
                                                @endif
                                            </div>
                                            <span class="text-[10px] text-slate-500 font-mono">{{ $reply->created_at?->diffForHumans() }}</span>
                                        </div>
                                    </div>

                                    @if($replyOwner)
                                        <button
                                            type="button"
                                            wire:click="deleteOwnComment({{ $reply->id }})"
                                            wire:confirm="Delete your reply? Any +10 CricGems awarded for it will be reversed."
                                            class="text-[10px] font-bold text-slate-500 hover:text-rose-400 transition px-2 py-0.5 rounded hover:bg-rose-500/10"
                                        >
                                            🗑️
                                        </button>
                                    @endif
                                </div>

                                <p class="text-xs text-slate-200 leading-relaxed whitespace-pre-line break-words">
                                    {{ $reply->body }}
                                </p>

                                <div class="flex items-center gap-2.5">
                                    <button
                                        type="button"
                                        wire:click="toggleLike({{ $reply->id }})"
                                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg border text-[11px] font-bold transition {{ $replyLiked ? 'bg-rose-500/15 border-rose-500/40 text-rose-400' : 'bg-slate-950 border-slate-800 text-slate-400 hover:text-rose-300' }}"
                                    >
                                        <span>{{ $replyLiked ? '❤️' : '🤍' }}</span>
                                        <span class="font-mono">{{ (int) $reply->likes_count }}</span>
                                    </button>

                                    <button
                                        type="button"
                                        wire:click="startReply({{ $reply->id }})"
                                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-slate-950 border border-slate-800 hover:border-amber-400/40 text-slate-400 hover:text-amber-300 text-[11px] font-bold transition"
                                    >
                                        <span>↩️</span>
                                        <span>Reply</span>
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        @empty
            <div class="p-6 rounded-2xl bg-slate-950/70 border border-slate-800 text-center space-y-1">
                <div class="text-2xl">💬</div>
                <p class="text-xs sm:text-sm font-bold text-slate-300">No comments yet — start the discussion!</p>
                <p class="text-[11px] text-slate-500">Be the first Captain to share your cricket take and earn +10 CricGems.</p>
            </div>
        @endforelse
    </div>
</section>
