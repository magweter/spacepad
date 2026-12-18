<?php

namespace App\Models;

use App\Enums\OnboardingQuestion;
use App\Enums\UsageType;
use App\Enums\WorkspaceRole;
use App\Services\BillingPlans;
use App\Services\InstanceService;
use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use LemonSqueezy\Laravel\Billable;
use LemonSqueezy\Laravel\Checkout;
use LemonSqueezy\Laravel\LemonSqueezy;
use LemonSqueezy\Laravel\Subscription;

class Workspace extends Model
{
    use Billable, HasFactory, HasUlid;

    /** Displays a non-profit gets with Pro for free; more need paid Pro. */
    public const NONPROFIT_DISPLAYS = 3;

    /** Displays the free plan keeps on. */
    public const FREE_DISPLAYS = 1;

    /** The labels an admin can give a workspace, to note what was agreed. */
    public const PLAN_LABELS = ['community' => 'Community', 'pro' => 'Pro', 'enterprise' => 'Enterprise'];

    protected $fillable = [
        'name',
        'is_unlimited',
        'is_manually_billed',
        'is_nonprofit',
        'pro_until',
        'plan_label',
        'manual_billing_unit_price',
        'billing_owner_user_id',
        'advertisement_enabled',
    ];

    protected $casts = [
        'is_unlimited' => 'boolean',
        'is_manually_billed' => 'boolean',
        'is_nonprofit' => 'boolean',
        'pro_until' => 'datetime',
        'advertisement_enabled' => 'boolean',
        'manual_billing_unit_price' => 'decimal:2',
        'switch_to_monthly_requested_at' => 'datetime',
        'skipped_setup_steps' => 'array',
    ];

    /**
     * Memoised billing owner, so repeated Pro checks in one request stay cheap.
     */
    private ?User $resolvedBillingOwner = null;

    /**
     * Get all members of the workspace
     */
    public function members(): BelongsToMany
    {
        // The pivot id is needed to address a specific membership from the members UI.
        return $this->belongsToMany(User::class, 'workspace_members')
            ->withPivot('id', 'role')
            ->withTimestamps();
    }

    public function cancellations(): HasMany
    {
        return $this->hasMany(SubscriptionCancellation::class);
    }

    public function latestCancellation(): HasOne
    {
        return $this->hasOne(SubscriptionCancellation::class)->latestOfMany();
    }

    /**
     * A cancellation made outside the app that still waits for its reason, if any.
     */
    public function pendingCancellationFeedback(): ?SubscriptionCancellation
    {
        if (config('settings.is_self_hosted')) {
            return null;
        }

        return $this->cancellations()
            ->whereNull('reason')
            ->whereNull('dismissed_at')
            ->latest()
            ->first();
    }

    /**
     * The subscription this workspace can cancel from the app, if any.
     *
     * Running or trialling, and not already cancelled. A subscription with a failed payment
     * is left to the billing portal, where the payment method can be fixed instead.
     */
    public function cancellableSubscription()
    {
        if (config('settings.is_self_hosted') || $this->is_manually_billed || $this->is_unlimited) {
            return null;
        }

        $subscription = $this->subscription();

        if (! $subscription || $subscription->cancelled() || $subscription->onGracePeriod()) {
            return null;
        }

        return $subscription->active() || $subscription->onTrial() ? $subscription : null;
    }

    public function onboardingAnswers(): HasMany
    {
        return $this->hasMany(OnboardingAnswer::class);
    }

    /**
     * The most recent answer this workspace gave to a question, skipped or not.
     */
    public function latestAnswer(OnboardingQuestion $question): ?OnboardingAnswer
    {
        return $this->onboardingAnswers()
            ->where('question', $question->value)
            ->latest('answered_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Get all displays in this workspace
     */
    public function displays(): HasMany
    {
        return $this->hasMany(Display::class);
    }

    /**
     * Get all devices in this workspace
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * Get all calendars in this workspace
     */
    public function calendars(): HasMany
    {
        return $this->hasMany(Calendar::class);
    }

    /**
     * Get all rooms in this workspace
     */
    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    /**
     * Get all boards in this workspace
     */
    public function boards(): HasMany
    {
        return $this->hasMany(Board::class);
    }

    /**
     * Get all invitations ever sent for this workspace
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(WorkspaceInvitation::class);
    }

    /**
     * Get all display profiles in this workspace
     */
    public function displayProfiles(): HasMany
    {
        return $this->hasMany(DisplayProfile::class);
    }

    /**
     * Get all connected Outlook accounts in this workspace
     */
    public function outlookAccounts(): HasMany
    {
        return $this->hasMany(OutlookAccount::class);
    }

    /**
     * Get all connected Google accounts in this workspace
     */
    public function googleAccounts(): HasMany
    {
        return $this->hasMany(GoogleAccount::class);
    }

    /**
     * Get all connected CalDAV accounts in this workspace
     */
    public function caldavAccounts(): HasMany
    {
        return $this->hasMany(CalDAVAccount::class);
    }

    /**
     * Get or generate a pairing code for this workspace.
     *
     * Workspace-scoped rather than user-scoped: the dashboard used to show the *owner's*
     * code while device pairing bound the tablet to the owner's primary workspace, so a
     * member pairing a tablet from workspace B ended up with a device in workspace A.
     *
     * @return string 6-digit connect code
     */
    public function getConnectCode(User $for): string
    {
        $review = static::reviewConnectCode();

        // Show the review account its own fixed code, so the dashboard and the code in the
        // app store review notes never disagree.
        if ($review && $review['workspace_id'] === $this->id && $review['user_id'] === $for->id) {
            return $review['code'];
        }

        $cacheKey = "workspace:{$this->id}:user:{$for->id}:connect-code";

        $connectCode = cache()->get($cacheKey);

        if (! $connectCode) {
            $expiresAt = now()->addMinutes(30);

            do {
                $connectCode = mt_rand(100000, 999999);
            } while (cache()->has("connect-code:$connectCode")
                || ($review && (string) $connectCode === $review['code']));

            cache()->put($cacheKey, $connectCode, $expiresAt);
            cache()->put("connect-code:$connectCode", [
                'user_id' => $for->id,
                'workspace_id' => $this->id,
            ], $expiresAt);
        }

        return (string) $connectCode;
    }

    /**
     * The fixed pairing code handed to app store reviewers, if one is configured.
     *
     * Unlike a normal connect code this one has no TTL and is never consumed, so it works
     * whenever a reviewer gets to it and survives being used by more than one of them. That
     * is a standing back door into a single account, so it only exists while the env vars
     * are set, and it should be cleared once the review is done.
     *
     * @return array{code: string, user_id: string, workspace_id: string|null}|null
     */
    private static function reviewConnectCode(): ?array
    {
        $code = config('settings.review_connect_code');
        $userId = config('settings.review_connect_user_id');

        if (blank($code) || blank($userId)) {
            return null;
        }

        return [
            'code' => (string) $code,
            'user_id' => (string) $userId,
            // Optional: without it AuthController falls back to the user's primary workspace.
            'workspace_id' => filled($workspaceId = config('settings.review_connect_workspace_id'))
                ? (string) $workspaceId
                : null,
        ];
    }

    /**
     * Retrieve and invalidate a connect code atomically, so it can only be used once.
     *
     * @return array{user_id: string, workspace_id: string|null}|null
     */
    public static function pullConnectCode(string $code): ?array
    {
        $review = static::reviewConnectCode();

        // Deliberately before the pull: the review code is never consumed, so a store
        // reviewer can pair as often as they like and a second reviewer still gets in.
        if ($review && hash_equals($review['code'], $code)) {
            logger()->info('Review connect code used', [
                'user_id' => $review['user_id'],
                'workspace_id' => $review['workspace_id'],
            ]);

            return [
                'user_id' => $review['user_id'],
                'workspace_id' => $review['workspace_id'],
            ];
        }

        $payload = cache()->pull("connect-code:$code");

        if ($payload === null) {
            return null;
        }

        // Codes minted before this became workspace-scoped stored a bare user id. The 30
        // minute TTL keeps that window tiny, but a deploy mid-pairing should still work.
        if (! is_array($payload)) {
            cache()->forget("user:$payload:connect-code");

            return ['user_id' => $payload, 'workspace_id' => null];
        }

        cache()->forget("workspace:{$payload['workspace_id']}:user:{$payload['user_id']}:connect-code");

        return $payload;
    }

    /**
     * True when the workspace holds no data at all.
     *
     * Covers every workspace-scoped table, so a single stray CalDAV account is enough to
     * make a workspace non-empty.
     */
    public function isEmpty(): bool
    {
        foreach (['displays', 'devices', 'boards', 'calendars', 'rooms', 'displayProfiles',
            'outlookAccounts', 'googleAccounts', 'caldavAccounts'] as $relation) {
            if ($this->{$relation}()->exists()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a user may delete this workspace themselves.
     *
     * Only for tidying up a leftover empty workspace — typically the personal one someone
     * had before joining their company's. Deliberately narrow: it must be empty, the user
     * must own it, they must have somewhere else to go, and nobody else may be left behind.
     */
    public function canBeDeletedBy(User $user): bool
    {
        if (! $this->isOwnedBy($user)) {
            return false;
        }

        if (! $this->isEmpty()) {
            return false;
        }

        // Deleting it would silently lock out whoever else is still in it.
        if ($this->members()->count() > 1) {
            return false;
        }

        if ($this->hasActiveSubscription()) {
            return false;
        }

        return $user->workspaces()
            ->where('workspaces.id', '!=', $this->id)
            ->wherePivotIn('role', [WorkspaceRole::OWNER->value, WorkspaceRole::ADMIN->value])
            ->exists();
    }

    /**
     * Whether a paid subscription is currently attached to this workspace.
     */
    public function hasActiveSubscription(): bool
    {
        if (config('settings.is_self_hosted')) {
            return false;
        }

        return $this->subscribed();
    }

    /**
     * The subscription that has not run out yet, newest first.
     *
     * Uses the eager-loaded collection when there is one, so a chunked walk over every
     * workspace does not turn into a query per row.
     */
    public function liveSubscription()
    {
        if ($this->relationLoaded('subscriptions')) {
            return $this->subscriptions
                ->filter(fn ($subscription) => $subscription->ends_at === null || $subscription->ends_at->isFuture())
                ->sortByDesc('created_at')
                ->first();
        }

        return $this->subscriptions()
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * How this workspace pays, in one word.
     *
     * The order matters: a workspace invoiced through our own accounting is "manual"
     * even if a stale Lemon Squeezy subscription is still hanging around, because the
     * manual arrangement is the one that decides what gets billed.
     */
    public function billingStatus(): string
    {
        if ($this->is_manually_billed) {
            return 'manual';
        }

        if ($this->is_unlimited) {
            return 'unlimited';
        }

        // A subscription a non-profit or a granted workspace took out wins: it is what they pay.
        if ($this->subscribed()) {
            return $this->liveSubscription()?->status ?? 'active';
        }

        if ($this->hasGrantedPro()) {
            return 'granted';
        }

        if ($this->is_nonprofit) {
            return 'nonprofit';
        }

        return $this->liveSubscription()?->status ?? 'none';
    }

    /**
     * Check if a user is a member of this workspace
     */
    public function hasMember(User $user): bool
    {
        return $this->members()->where('user_id', $user->id)->exists();
    }

    /**
     * Get the owner(s) of the workspace (members with 'owner' role)
     */
    public function owners()
    {
        return $this->members()->wherePivot('role', WorkspaceRole::OWNER->value);
    }

    /**
     * Check if a user is the owner of this workspace
     */
    public function isOwnedBy(User $user): bool
    {
        return $this->members()->where('user_id', $user->id)->wherePivot('role', WorkspaceRole::OWNER->value)->exists();
    }

    /**
     * Check if a user can manage this workspace (owner or admin)
     */
    public function canBeManagedBy(User $user): bool
    {
        $member = $this->members()->where('user_id', $user->id)->first();
        if (! $member) {
            return false;
        }

        $role = $member->pivot->role instanceof WorkspaceRole
            ? $member->pivot->role
            : WorkspaceRole::from($member->pivot->role);

        return $role->canManage();
    }

    /**
     * Get the role of a user in this workspace
     */
    public function getUserRole(User $user): ?WorkspaceRole
    {
        $member = $this->members()->where('user_id', $user->id)->first();
        if (! $member) {
            return null;
        }

        $role = $member->pivot->role;

        return $role instanceof WorkspaceRole ? $role : WorkspaceRole::from($role);
    }

    /**
     * The user who carries billing for this workspace.
     *
     * Prefers the explicitly recorded billing owner, falling back to the earliest owner
     * membership for workspaces created before that column existed.
     */
    public function billingOwner(): ?User
    {
        if ($this->resolvedBillingOwner) {
            return $this->resolvedBillingOwner;
        }

        if ($this->billing_owner_user_id) {
            $owner = $this->billingOwnerUser;

            if ($owner) {
                return $this->resolvedBillingOwner = $owner;
            }
        }

        // Resolve the fallback from the loaded members where there are any. Without this a
        // list of workspaces runs a query per row that has no recorded owner, which is most
        // of them.
        if ($this->relationLoaded('members')) {
            return $this->resolvedBillingOwner = $this->members
                ->filter(fn (User $member) => WorkspaceRole::fromPivot($member->pivot->role) === WorkspaceRole::OWNER)
                ->sortBy([['pivot.created_at', 'asc'], ['id', 'asc']])
                ->first();
        }

        return $this->resolvedBillingOwner = $this->owners()
            ->orderByPivot('created_at')
            ->orderBy('users.id')
            ->first();
    }

    public function billingOwnerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'billing_owner_user_id');
    }

    /**
     * The name Lemon Squeezy should invoice. Without this override the trait would send the
     * workspace name ("Jan's Workspace") as the customer name.
     */
    public function lemonSqueezyName(): ?string
    {
        return $this->billingOwner()?->name ?? $this->name;
    }

    public function lemonSqueezyEmail(): ?string
    {
        return $this->billingOwner()?->email;
    }

    /**
     * Whether this workspace has Pro.
     *
     * Authoritative: billing lives here now. Replaces the previous loop over owners (one
     * query per owner) with a single check on the workspace's own state.
     */
    public function hasPro(): bool
    {
        if (config('settings.is_self_hosted')) {
            // Faithful port of the old per-user rule: a PERSONAL usage type is exempt from
            // the soft limit, and an instance license covers everyone.
            return InstanceService::hasValidLicense()
                || $this->owners()->where('usage_type', UsageType::PERSONAL->value)->exists();
        }

        return $this->is_unlimited || $this->is_manually_billed || $this->subscribed()
            || $this->is_nonprofit || $this->hasGrantedPro();
    }

    /**
     * Pro given by hand for a fixed time, still running.
     */
    public function hasGrantedPro(): bool
    {
        return $this->pro_until !== null && $this->pro_until->isFuture();
    }

    /**
     * How many displays may be live: null for no limit. Paid Pro (a subscription, invoiced by us,
     * unlimited or given for a time) has none, a non-profit has three, the free plan one. On a
     * self-hosted instance the license decides, as before.
     */
    public function displayLimit(): ?int
    {
        if (config('settings.is_self_hosted')) {
            return $this->hasPro() ? null : self::FREE_DISPLAYS;
        }

        if ($this->is_unlimited || $this->is_manually_billed || $this->subscribed() || $this->hasGrantedPro()) {
            return null;
        }

        return $this->is_nonprofit ? self::NONPROFIT_DISPLAYS : self::FREE_DISPLAYS;
    }

    /**
     * Monthly list price per billable unit, falling back to the global default.
     */
    public function getManualBillingUnitPrice(): float
    {
        return (float) ($this->manual_billing_unit_price ?? config('settings.unit_price') ?? 0);
    }

    /**
     * The price per unit to quote on this workspace's own subscription card, or null when
     * there is nothing honest to quote.
     *
     * Two billing routes, two prices. A manually billed workspace is invoiced by us, so it
     * sees the price we actually invoice, including a negotiated one: quoting the list price
     * to a non-profit on a discount contradicts the invoice that lands in its inbox. Every
     * other workspace is charged by Lemon Squeezy, which only knows the list price.
     *
     * Null on a self-hosted instance (nothing is billed per unit there), for an unlimited
     * workspace (it is never charged) and when no list price is configured at all.
     */
    public function getQuotedUnitPrice(): ?float
    {
        if (config('settings.is_self_hosted') || $this->is_unlimited) {
            return null;
        }

        $price = $this->is_manually_billed
            ? $this->getManualBillingUnitPrice()
            : $this->subscribedUnitPrice() ?? (float) (config('settings.unit_price') ?? 0);

        return $price > 0 ? $price : null;
    }

    /**
     * What Lemon Squeezy actually charges this workspace per unit, or null if that is not
     * known yet.
     *
     * Taken from the analytics snapshot, which app:refresh-analytics resolves from the Lemon
     * Squeezy API: a coupon, a grandfathered price and a yearly interval are all already
     * accounted for there, so this beats quoting the list price at a customer who is not on
     * it. Read from the snapshot rather than live because a page render must never wait on
     * their API.
     *
     * Per unit rather than the stored monthly total, so the amount shown follows today's
     * usage instead of the usage at the last refresh.
     */
    private function subscribedUnitPrice(): ?float
    {
        try {
            $snapshot = DB::table('analytics_workspaces')
                ->where('workspace_id', $this->id)
                ->first(['mrr_current', 'units']);
        } catch (\Throwable) {
            // The table is cloud-only and this must never take a page down with it.
            return null;
        }

        if (! $snapshot || (float) $snapshot->mrr_current <= 0) {
            return null;
        }

        return (float) $snapshot->mrr_current / max(1, (int) $snapshot->units);
    }

    /**
     * Currency symbol belonging to getQuotedUnitPrice().
     *
     * Manual invoices are raised in euro by our own accounting. Lemon Squeezy charges in the
     * store currency, US dollars, so its customers must not be shown euro amounts.
     */
    public function getQuotedCurrencySymbol(): string
    {
        return $this->is_manually_billed ? '€' : '$';
    }

    /**
     * Locally computed MRR for a manually-billed workspace.
     *
     * Counts default to the workspace's own, which is what every caller wants. The
     * arguments exist for the "what would this cost at N units" preview on the admin
     * screen, where the point is to price something other than today's usage.
     */
    public function calculateManualMrr(?int $displaysCount = null, ?int $boardsCount = null): float
    {
        $units = self::calculateUsage(
            $displaysCount ?? (int) $this->displays_count,
            $boardsCount ?? (int) $this->boards_count,
        );

        return $this->getManualBillingUnitPrice() * max(1, $units);
    }

    /**
     * Billable units for a given number of displays and boards.
     *
     * The single home for this formula, which was previously repeated in five places.
     */
    public static function calculateUsage(int $displays, int $boards): int
    {
        return $displays + ($boards * 2);
    }

    /**
     * A checkout for this workspace's Pro subscription.
     *
     * Authorize before calling — only an owner should be able to start one. Not cached: the
     * vendor's Checkout::url() performs a live API call, so caching the object saved
     * nothing while making stale checkout links possible.
     */
    public function getCheckoutUrl(?string $redirectUrl = null): ?Checkout
    {
        if (config('settings.is_self_hosted')) {
            return null;
        }

        return $this->subscribe(config('settings.cloud_hosted_pro_plan_id'))
            ->redirectTo($redirectUrl ?? route('dashboard'));
    }

    /**
     * Whether the owner can move this workspace from a monthly to a yearly subscription.
     *
     * A trial counts: the yearly checkout is paid straight away and the trial is cancelled.
     */
    public function canSwitchToYearly(): bool
    {
        if (! $this->canSwitchInterval()) {
            return false;
        }

        $subscription = $this->liveSubscription();

        return $subscription !== null
            && $subscription->ends_at === null
            && in_array($subscription->status, [Subscription::STATUS_ACTIVE, Subscription::STATUS_ON_TRIAL], true)
            && ! BillingPlans::isYearly($subscription);
    }

    /**
     * Whether the owner can ask to go from yearly back to monthly.
     *
     * The switch itself happens the day before the paid year ends; until then the request is
     * only a flag, which is also what makes it possible to take it back.
     */
    public function canSwitchToMonthly(): bool
    {
        if (! $this->canSwitchInterval()) {
            return false;
        }

        $subscription = $this->liveSubscription();

        return $subscription !== null
            && $subscription->ends_at === null
            && in_array($subscription->status, [Subscription::STATUS_ACTIVE, Subscription::STATUS_PAST_DUE], true)
            && BillingPlans::isYearly($subscription);
    }

    /**
     * A Lemon Squeezy checkout for a year of the current usage, at the current list price.
     *
     * Built by hand because the vendor's Checkout has no way to set a quantity. The payload
     * otherwise mirrors it, including the custom data the webhook uses to find this workspace.
     */
    public function getYearlySwitchCheckoutUrl(): string
    {
        $variant = BillingPlans::switchYearlyVariantId();

        $response = LemonSqueezy::api('POST', 'checkouts', [
            'data' => [
                'type' => 'checkouts',
                'attributes' => [
                    'checkout_data' => array_filter([
                        'name' => (string) $this->lemonSqueezyName(),
                        'email' => (string) $this->lemonSqueezyEmail(),
                        'variant_quantities' => [
                            ['variant_id' => (int) $variant, 'quantity' => max(1, $this->getTotalUsageCount())],
                        ],
                        'custom' => [
                            'billable_id' => (string) $this->getKey(),
                            'billable_type' => $this->getMorphClass(),
                            'subscription_type' => Subscription::DEFAULT_TYPE,
                        ],
                    ], fn ($value) => $value !== ''),
                    // No discount field: a switch is always at the current list price.
                    'checkout_options' => ['discount' => false],
                    'product_options' => [
                        // Marked, so the thank-you page does not count an existing customer
                        // as a new conversion.
                        'redirect_url' => route('billing.thanks', ['switched' => 1]),
                    ],
                    // A link paid much later would add a second yearly subscription, and the
                    // year paid first would then be cancelled as superseded.
                    'expires_at' => now()->addHour()->toIso8601String(),
                ],
                'relationships' => [
                    'store' => ['data' => ['type' => 'stores', 'id' => (string) config('lemon-squeezy.store')]],
                    'variant' => ['data' => ['type' => 'variants', 'id' => $variant]],
                ],
            ],
        ]);

        return $response['data']['attributes']['url'];
    }

    /**
     * Subscriptions still running next to the given (yearly) one, which it replaces.
     *
     * @return Collection<int, Subscription>
     */
    public function subscriptionsSupersededBy(Subscription $current)
    {
        return $this->subscriptions()
            ->whereKeyNot($current->getKey())
            ->whereNotIn('status', [Subscription::STATUS_CANCELLED, Subscription::STATUS_EXPIRED])
            ->whereNull('ends_at')
            ->get();
    }

    /**
     * The conditions both switch directions share.
     */
    private function canSwitchInterval(): bool
    {
        return ! config('settings.is_self_hosted')
            && ! $this->is_manually_billed
            && ! $this->is_unlimited
            && BillingPlans::canSwitch();
    }

    /**
     * Whether this workspace can be sent to the Lemon Squeezy customer portal.
     *
     * The one place the conditions live, so the button on the workspace page and the guard
     * in BillingController can never disagree about who gets one.
     */
    public function hasBillingPortal(): bool
    {
        // A self-hosted instance runs without the lemon_squeezy_* tables at all
        // (LemonSqueezy::ignoreMigrations() in AppServiceProvider), and a manually billed
        // workspace is not a Lemon Squeezy customer in the first place.
        if (config('settings.is_self_hosted') || $this->is_manually_billed) {
            return false;
        }

        // Not every Pro workspace has a customer row: the repoint migration left the row on
        // the user where a workspace already had one of its own.
        return $this->customer?->lemon_squeezy_id !== null;
    }

    /**
     * The billable units this workspace currently uses.
     *
     * Read from the counter columns, never counted. WorkspaceUsageService is the only
     * thing that writes them and app:reconcile-workspace-usage is what proves they are
     * right, so the team page, the admin screen, the analytics snapshot and the Lemon
     * Squeezy quantity all necessarily agree.
     */
    public function getTotalUsageCount(): int
    {
        return self::calculateUsage((int) $this->displays_count, (int) $this->boards_count);
    }

    /**
     * The same figure, broken out for the people looking at their invoice.
     *
     * @return array{displays: int, boards: int, board_usage: int, total: int}
     */
    public function getUsageBreakdown(): array
    {
        $displayCount = (int) $this->displays_count;
        $boardCount = (int) $this->boards_count;

        return [
            'displays' => $displayCount,
            'boards' => $boardCount,
            'board_usage' => $boardCount * 2,
            'total' => self::calculateUsage($displayCount, $boardCount),
        ];
    }
}
