<?php

namespace App\Support;

use App\Enums\WorkspaceRole;
use App\Models\Workspace;
use Illuminate\Http\Request;

/**
 * What the portal shell around an Inertia page shows: the workspace and its switcher, the
 * navigation and who is signed in. Pages that are not rebuilt yet are linked as they are.
 */
class PortalShell
{
    /**
     * @return array<string, mixed>
     */
    public static function for(Request $request, Workspace $workspace, string $active): array
    {
        $user = $request->user();
        $role = $workspace->members()->whereKey($user->id)->first()?->pivot?->role;
        $hasPro = $workspace->hasPro();

        $nav = [
            ['key' => 'overview', 'label' => 'Overview', 'icon' => 'overview', 'href' => route('dashboard')],
            // 'new' shows a green label in the sidebar while the page is new.
            ['key' => 'live', 'label' => 'Live view', 'icon' => 'live', 'href' => route('live.index'), 'new' => true],
            ['key' => 'displays', 'label' => 'Displays', 'icon' => 'displays', 'href' => route('displays.index'), 'count' => $workspace->displays()->count()],
            ['key' => 'boards', 'label' => 'Boards', 'icon' => 'boards', 'href' => route('boards.index')],
            ['key' => 'profiles', 'label' => 'Profiles', 'icon' => 'profiles', 'href' => route('profiles.index')],
            ['key' => 'calendars', 'label' => 'Calendars', 'icon' => 'calendars', 'href' => route('calendars.index')],
            // Team is for owners and admins only, see WorkspacePolicy::viewMembers().
            $user->can('viewMembers', $workspace)
                ? ['key' => 'team', 'label' => 'Team', 'icon' => 'team', 'href' => route('workspaces.members')]
                : null,
            ['key' => 'billing', 'label' => 'Billing', 'icon' => 'billing', 'href' => route('billing.index')],
            ['key' => 'settings', 'label' => 'Settings', 'icon' => 'settings', 'href' => route('settings.index')],
        ];
        $nav = array_values(array_filter($nav));
        // The divider opens the workspace group, whichever item comes first in it.
        foreach ($nav as $i => $item) {
            if (in_array($item['key'], ['team', 'billing'], true)) {
                $nav[$i]['divider'] = true;
                break;
            }
        }

        // The admin panel, for Spacepad admins only and never while impersonating someone (the
        // admin controllers refuse that too, see ChecksAdminAccess).
        if ($user->isAdmin() && ! $request->session()->get('impersonating') && ! config('settings.is_self_hosted')) {
            $nav[] = ['key' => 'admin', 'label' => 'Admin', 'icon' => 'shield', 'href' => route('admin.index'), 'divider' => true];
        }

        // The plan as a label: Enterprise is the plan an admin recorded as agreed, on top of Pro. A
        // non-profit without a subscription of its own gets its own label.
        $tier = match (true) {
            ! $hasPro => 'free',
            $workspace->plan_label === 'enterprise' => 'enterprise',
            ! config('settings.is_self_hosted') && $workspace->billingStatus() === 'nonprofit' => 'nonprofit',
            default => 'pro',
        };

        return [
            'workspace' => $workspace->name,
            'plan' => self::planText($workspace, $tier),
            'tier' => $tier,
            'user' => $user->name,
            'role' => $role ? WorkspaceRole::fromPivot($role)->label() : null,
            'nav' => array_map(fn ($item) => $item + ['active' => $item['key'] === $active], $nav),
            'workspaces' => $user->workspaces()->orderBy('name')->get(['workspaces.id', 'workspaces.name'])
                ->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'current' => $w->id === $workspace->id])->values()->all(),
            'switchUrl' => route('workspaces.switch'),
            'createWorkspaceUrl' => route('workspaces.store'),
            'logout' => route('logout'),
            'account' => route('profile.show'),
            'accountActive' => $active === 'account',
        ];
    }

    /**
     * The plan in words under the workspace name. The label beside the logo only says Pro or
     * Enterprise; this line says how the workspace got there.
     */
    private static function planText(Workspace $workspace, string $tier): string
    {
        if ($tier === 'free') {
            return 'Free plan';
        }

        if ($tier === 'enterprise' || config('settings.is_self_hosted')) {
            return $tier === 'enterprise' ? 'Enterprise plan' : 'Pro plan';
        }

        return match ($workspace->billingStatus()) {
            'on_trial' => ($ends = $workspace->liveSubscription()?->trial_ends_at)
                ? 'Pro trial until '.$ends->format('j M')
                : 'Pro trial',
            'granted' => 'Pro until '.$workspace->pro_until->format('j M Y'),
            'nonprofit' => 'Non-profit plan',
            default => 'Pro plan',
        };
    }
}
