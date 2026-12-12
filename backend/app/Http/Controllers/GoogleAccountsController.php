<?php

namespace App\Http\Controllers;

use App\Enums\GoogleBookingMethod;
use App\Enums\PermissionType;
use App\Exceptions\CalendarAccountMismatch;
use App\Exceptions\CalendarReauthRequired;
use App\Http\Controllers\Concerns\VerifiesOAuthState;
use App\Models\GoogleAccount;
use App\Services\FunnelTracking;
use App\Services\GoogleService;
use App\Support\OnboardingReturn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class GoogleAccountsController extends Controller
{
    use VerifiesOAuthState;

    protected GoogleService $googleService;

    public function __construct(GoogleService $googleService)
    {
        $this->googleService = $googleService;
    }

    public function setBookingMethod(Request $request): RedirectResponse
    {
        $request->validate([
            'google_account_id' => ['required', Rule::exists('google_accounts', 'id')],
            'booking_method' => ['required', Rule::in(['service_account', 'user_account'])],
        ]);

        $googleAccount = GoogleAccount::findOrFail($request->google_account_id);

        $this->authorize('update', $googleAccount);

        $googleAccount->update([
            'booking_method' => GoogleBookingMethod::from($request->booking_method),
        ]);

        // If service account method selected, redirect to upload service account file
        if ($request->booking_method === 'service_account') {
            return redirect()->route('calendars.index')
                ->with('open-service-account-modal', $googleAccount->id)
                ->with('success', 'Booking method set. Please upload your service account file.');
        }

        return redirect()->route('calendars.index')->with('success', 'Booking method has been set successfully.');
    }

    public function auth(Request $request): RedirectResponse
    {
        $request->validate([
            'permission_type' => ['required', new Enum(PermissionType::class)],
            'reconnect' => ['nullable', 'string'],
        ]);

        // Signing in again for one account: remember which, so the callback updates that account
        // (in its own workspace) instead of connecting a new one.
        session()->forget('google_reconnect');
        if ($request->filled('reconnect')) {
            $account = GoogleAccount::findOrFail($request->input('reconnect'));
            $this->authorize('update', $account);
            session(['google_reconnect' => $account->id]);
        }

        $permissionType = PermissionType::from($request->permission_type);

        // Store permission type in session
        session(['google_permission_type' => $request->permission_type]);
        OnboardingReturn::remember($request);

        // Bind the flow to this session. The callback only exchanges a code that comes back
        // with the same state, so a code captured by someone else cannot be planted here.
        $state = Str::random(40);
        session(['google_oauth_state' => $state]);

        // Proceed to OAuth - booking method will be set after connection
        return redirect($this->googleService->getAuthUrl($permissionType, $state));
    }

    /**
     * Handle service account file upload for workspace accounts.
     */
    public function uploadServiceAccount(Request $request): RedirectResponse
    {
        $request->validate([
            'google_account_id' => ['required', Rule::exists('google_accounts', 'id')],
            'service_account_file' => [
                'required',
                'file',
                'mimes:json',
                'max:50', // Max 50KB
                function ($attribute, $value, $fail) {
                    $content = file_get_contents($value->getRealPath());
                    $json = json_decode($content, true);

                    if (! $json || ! isset($json['type']) || $json['type'] !== 'service_account') {
                        $fail('The file must be a valid Google Service Account JSON file.');
                    }

                    $required = ['private_key', 'client_email', 'project_id'];
                    foreach ($required as $field) {
                        if (! isset($json[$field])) {
                            $fail("The service account file is missing required field: {$field}");
                        }
                    }
                },
            ],
        ]);

        $googleAccount = GoogleAccount::findOrFail($request->google_account_id);

        $this->authorize('update', $googleAccount);

        // Ensure it's a workspace account
        if (! $googleAccount->isBusiness()) {
            return redirect()->route('calendars.index')->with('error', 'Service account is only required for Google Workspace accounts.');
        }

        // Store the file per workspace, so a colleague re-uploading it lands in the same
        // place. Existing accounts keep working either way: the path is persisted on the
        // record, so previously uploaded user-scoped files stay readable.
        $directory = 'google-service-accounts/'.($googleAccount->workspace_id ?? $googleAccount->user_id);
        $fileName = 'google-account-'.$googleAccount->id.'-'.time().'.json';
        $filePath = $directory.'/'.$fileName;

        // Delete old file if exists
        if ($googleAccount->service_account_file_path && Storage::exists($googleAccount->service_account_file_path)) {
            Storage::delete($googleAccount->service_account_file_path);
        }

        // Read file content and encrypt it before storing
        $fileContent = file_get_contents($request->file('service_account_file')->getRealPath());
        $encryptedContent = Crypt::encryptString($fileContent);

        // Store encrypted file - explicitly construct path to ensure correct value is stored
        if (! Storage::put($filePath, $encryptedContent)) {
            return redirect()->route('calendars.index')->with('error', 'Failed to save service account file. Please try again.');
        }

        // Update account with file path and upgrade to WRITE permission
        $googleAccount->update([
            'service_account_file_path' => $filePath,
            'permission_type' => PermissionType::WRITE,
        ]);

        return redirect()->route('calendars.index')->with('success', 'Service account file uploaded successfully. Your account has been upgraded to Read & Write. You can now book rooms directly.');
    }

    /**
     * @throws \Exception
     */
    public function callback(): RedirectResponse
    {
        if (request()->has('error')) {
            return OnboardingReturn::back()->with('error', 'Failed to connect to Google. Please try again.');
        }

        if (! $this->stateMatchesSession('google_oauth_state')) {
            session()->forget(['google_permission_type', 'google_reconnect']);
            session()->forget('google_booking_method');

            return OnboardingReturn::back()->with('error', 'The Google sign-in could not be verified. Please try connecting again.');
        }

        $authCode = request('code');
        $permissionType = PermissionType::from(session('google_permission_type', PermissionType::READ->value));

        // Clear the session values after retrieving them
        session()->forget('google_permission_type');
        session()->forget('google_booking_method');

        $reconnect = ($id = session()->pull('google_reconnect')) ? GoogleAccount::find($id) : null;
        if ($reconnect && auth()->user()->cannot('update', $reconnect)) {
            $reconnect = null;
        }
        $workspace = $reconnect?->workspace ?? auth()->user()->getSelectedWorkspace();

        // Don't set booking_method initially - will be set based on account type
        try {
            $googleAccount = $this->googleService->authenticateGoogleAccount(
                $authCode,
                $permissionType,
                null,
                $workspace,
                $reconnect,
            );
        } catch (CalendarAccountMismatch|CalendarReauthRequired $e) {
            return OnboardingReturn::back()->with('error', $e->getMessage());
        }

        FunnelTracking::calendarConnected($workspace, $googleAccount->wasRecentlyCreated);

        // If write permission, automatically detect account type and set booking method
        if ($permissionType === PermissionType::WRITE) {
            // Refresh account to get hosted_domain
            $googleAccount->refresh();

            // If personal account, automatically set to USER_ACCOUNT
            if (! $googleAccount->isBusiness()) {
                $googleAccount->update([
                    'booking_method' => GoogleBookingMethod::USER_ACCOUNT,
                ]);

                return OnboardingReturn::redirect('room', 'calendars.index', ['account' => $googleAccount->id])
                    ->with('success', 'Google account "'.$googleAccount->email.'" has been connected successfully.');
            }

            // From the display setup: book through the signed-in account for now and carry on
            // with the setup. A service account can be picked later on the Calendars page.
            if (OnboardingReturn::active()) {
                $googleAccount->booking_method ??= GoogleBookingMethod::USER_ACCOUNT;
                $googleAccount->save();

                return OnboardingReturn::redirect('room', 'calendars.index', ['account' => $googleAccount->id])
                    ->with('success', 'Google account "'.$googleAccount->email.'" has been connected successfully.');
            }

            // If workspace account, show booking method selection modal
            return redirect()->route('calendars.index')
                ->with('success', 'Google account "'.$googleAccount->email.'" has been connected successfully.')
                ->with('open-google-booking-method-modal', $googleAccount->id);
        }

        return OnboardingReturn::redirect('room', 'calendars.index', ['account' => $googleAccount->id])->with('success', 'Google account "'.$googleAccount->email.'" has been connected successfully.');
    }

    public function delete(GoogleAccount $googleAccount): RedirectResponse
    {
        $this->authorize('delete', $googleAccount);

        if ($googleAccount->calendars()->exists()) {
            return redirect()->route('calendars.index')->with('error', 'Cannot disconnect this account because it is used by one or more displays.');
        }

        // Delete service account file if it exists
        if ($googleAccount->service_account_file_path && Storage::exists($googleAccount->service_account_file_path)) {
            Storage::delete($googleAccount->service_account_file_path);
        }

        $googleAccount->delete();

        return redirect()->route('calendars.index')->with('status', 'Google account has been removed successfully.');
    }
}
