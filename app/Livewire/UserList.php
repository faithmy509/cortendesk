<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Strategy;
use App\Models\User;
use App\Services\UserEntitlement;
use App\Support\QuickAccount;
use App\Support\ValidityWindow;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class UserList extends Component
{
    use AuthorizesConsole, WithPagination;

    protected string $paginationTheme = 'bootstrap';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $role = 'all';

    #[Url(except: 'all')]
    public string $status = 'all';

    public int $perPage = 20;

    // Modal state — null means "create", otherwise id of user being edited.
    public bool $showModal = false;

    public ?int $editing = null;

    public string $username = '';

    public string $name = '';

    public string $email = '';

    /** Operator note / order number; searchable, editable on the Users screen. */
    public string $note = '';

    /** @var array<int,int> user_group ids this user belongs to */
    public array $user_group_ids = [];

    public bool $is_admin = false;

    /**
     * Delegated role for the user being edited; null = standard user. Named
     * role_id on purpose — $role above is the list filter, not the editor.
     */
    public ?int $role_id = null;

    public bool $is_active = true;

    /** Service entitlement: max devices this user may own, and validity window. */
    public int $device_limit = 150;

    /**
     * Max simultaneous remote-control sessions; null / '' = installation
     * default. Deliberately untyped: Livewire would cast an empty input to 0
     * on an int property, which would silently mean "no limit" instead.
     */
    public $max_sessions = null;

    public ?string $valid_from = null;

    public ?string $valid_until = null;

    public string $password = '';

    /** @var array<int,int> device_group ids this user may access (non-admins) */
    public array $device_group_ids = [];

    // --- One-click account (sell on Xianyu/Taobao) ---------------------------
    // Super-admin only: it mints an account with entitlement in one step.
    public bool $showQuickModal = false;

    /** 'month' | 'year' — billing period counted from now. */
    public string $quickPlan = 'month';

    /** Optional operator note (e.g. Xianyu order number), stored on the user. */
    public string $quickNote = '';

    /** The generated result, shown once so the operator can copy the message. */
    public ?array $quickResult = null;

    // --- Editable delivery-message template (super admin only) --------------
    public bool $showTemplateModal = false;

    public string $quickTemplate = '';

    /** Rendered with sample values so the operator can preview edits. */
    public string $templatePreview = '';

    // "Assign devices" modal — bulk-set the owner of several devices at once.
    public bool $showAssignModal = false;

    public ?int $assignUserId = null;

    public string $assignSearch = '';

    /** @var array<int,int> device ids selected in the assign modal */
    public array $assignDeviceIds = [];

    /** The Users screen needs "View"; every mutator below re-checks "Manage". */
    public function mount(): void
    {
        $this->authorizeConsole('user', 'r');
    }

    /**
     * Guard the target of a delegated user-manager's action (PLAN D4).
     *
     * A role-holder may only touch plain users: never themselves (self-edit is
     * the shortest path to granting yourself a device group or a better role —
     * My Account is where you edit yourself), never a super-admin, and never
     * another role-holder. A full administrator is unaffected.
     */
    private function guardTarget(User $target): void
    {
        if (auth()->user()?->is_admin) {
            return;
        }

        abort_if($target->id === auth()->id(), 403);
        abort_if($target->is_admin || $target->role_id !== null, 403);
    }

    /**
     * Combine what a delegated actor is allowed to grant with what the target
     * already holds beyond the actor's reach.
     *
     * The out-of-reach rows were never rendered in the editor, so saving that
     * editor must not silently revoke them: an actor can only ever add or remove
     * within their own scope.
     *
     * @param  array<int,int>  $allowed  clamped ids the form submitted
     * @param  array<int,int>  $existing  ids the target already holds
     * @param  array<int,int>  $reachable  the subset of $existing the actor may manage
     * @return array<int,int>
     */
    private function mergeGrants(array $allowed, array $existing, array $reachable): array
    {
        return array_values(array_unique(array_merge($allowed, array_diff($existing, $reachable))));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedRole(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    /** An empty number input means "use the installation default", not zero. */
    public function updatingMaxSessions(mixed &$value): void
    {
        if ($value === '' || $value === null) {
            $value = null;
        }
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'role', 'status');
        $this->resetPage();
    }

    public function create(): void
    {
        $this->authorizeConsole('user', 'rw');

        $this->resetForm();
        $this->showModal = true;
    }

    // --- One-click account ---------------------------------------------------

    /** Open the quick-create modal. Entitlement minting is super-admin only. */
    public function openQuick(): void
    {
        $this->authorizeConsole('user', 'rw');
        abort_unless(auth()->user()?->is_admin, 403);

        $this->reset('quickPlan', 'quickNote', 'quickResult');
        $this->quickPlan = 'month';
        $this->showQuickModal = true;
    }

    public function closeQuick(): void
    {
        $this->showQuickModal = false;
        $this->reset('quickPlan', 'quickNote', 'quickResult');
        $this->resetValidation();
    }

    /**
     * Mint a customer account in one step: random credentials, validity from
     * now in Beijing time, default quota. Returns the message in $quickResult
     * so the operator can copy it straight to the buyer. The plaintext
     * password is only held for this render — it is never retrievable again.
     */
    public function quickCreate(): void
    {
        $this->authorizeConsole('user', 'rw');
        abort_unless(auth()->user()?->is_admin, 403);

        $validated = $this->validate([
            'quickPlan' => ['required', Rule::in(array_keys(QuickAccount::PLANS))],
            'quickNote' => ['nullable', 'string', 'max:480'],
        ]);

        // Collision is vanishingly unlikely, but retry rather than fail or
        // (worse) throw a duplicate-key error at the operator.
        $username = QuickAccount::username();
        for ($attempt = 0; $attempt < 12 && User::where('username', $username)->exists(); $attempt++) {
            $username = QuickAccount::username();
        }
        abort_if(User::where('username', $username)->exists(), 500, 'Could not allocate a unique username');

        $password = QuickAccount::password();
        $window = QuickAccount::window($validated['quickPlan']);
        $note = trim((string) ($validated['quickNote'] ?? ''));

        $user = User::create([
            'username' => $username,
            'password' => $password,
            'name' => '发货 '.QuickAccount::label($validated['quickPlan']),
            'note' => $note !== ''
                ? mb_substr('一键发货 '.QuickAccount::label($validated['quickPlan']).' — '.$note, 0, 500)
                : '一键发货 '.QuickAccount::label($validated['quickPlan']),
            'is_admin' => false,
            'is_active' => true,
            'device_limit' => 150,
            'max_sessions' => null, // installation default
            'valid_from' => ValidityWindow::toUtc($window['from']),
            'valid_until' => ValidityWindow::toUtc($window['until']),
        ]);

        ConsoleAudit::record(
            'user.quick-create',
            'Quick-created user '.$username.' ('.QuickAccount::label($validated['quickPlan']).', until '.$window['until'].')',
            'user',
            $username,
        );

        $console = rtrim(url('/'), '/');
        $this->quickResult = [
            'username' => $username,
            'password' => $password,
            'plan' => QuickAccount::label($validated['quickPlan']),
            'valid_until' => ValidityWindow::display($user->valid_until),
            'device_limit' => (string) 150,
            'max_sessions' => (string) (int) config('ourdesk.max_active_sessions', 5),
            'order_no' => $note,
            'message' => QuickAccount::message([
                'username' => $username,
                'password' => $password,
                'console' => $console,
                'setup' => $console.'/client-setup',
                'valid_until' => ValidityWindow::display($user->valid_until),
                'plan' => QuickAccount::label($validated['quickPlan']),
                'device_limit' => '150',
                'max_sessions' => (string) (int) config('ourdesk.max_active_sessions', 5),
                'order_no' => $note,
            ]),
        ];
    }

    // --- Delivery-message template ------------------------------------------

    /** Open the template editor with the currently effective template. */
    public function openTemplate(): void
    {
        $this->authorizeConsole('user', 'rw');
        abort_unless(auth()->user()?->is_admin, 403);

        $this->quickTemplate = QuickAccount::template();
        $this->refreshTemplatePreview();
        $this->showTemplateModal = true;
    }

    public function closeTemplate(): void
    {
        $this->showTemplateModal = false;
        $this->resetValidation();
    }

    /** Re-render the preview whenever the operator edits the template. */
    public function updatedQuickTemplate(): void
    {
        if ($this->showTemplateModal) {
            $this->refreshTemplatePreview();
        }
    }

    public function saveTemplate(): void
    {
        $this->authorizeConsole('user', 'rw');
        abort_unless(auth()->user()?->is_admin, 403);

        $this->validate([
            'quickTemplate' => ['required', 'string', 'max:20000'],
        ]);

        // Normalise CRLF from Windows copy/paste before it reaches buyers.
        $template = str_replace("\r\n", "\n", $this->quickTemplate);
        Setting::put(QuickAccount::TEMPLATE_KEY, $template);
        $this->quickTemplate = $template;
        $this->refreshTemplatePreview();

        ConsoleAudit::record(
            'user.quick-template',
            'Updated one-click delivery message template',
            'user',
        );
    }

    public function resetTemplate(): void
    {
        $this->authorizeConsole('user', 'rw');
        abort_unless(auth()->user()?->is_admin, 403);

        Setting::put(QuickAccount::TEMPLATE_KEY, null);
        $this->quickTemplate = QuickAccount::template();
        $this->refreshTemplatePreview();

        ConsoleAudit::record(
            'user.quick-template',
            'Reset one-click delivery message template to default',
            'user',
        );
    }

    private function refreshTemplatePreview(): void
    {
        $console = rtrim(url('/'), '/');
        $this->templatePreview = QuickAccount::render($this->quickTemplate, [
            'username' => 'uabc234xyz',
            'password' => 'Example!Pass123',
            'console' => $console,
            'setup' => $console.'/client-setup',
            'valid_until' => '2027-01-09 18:30',
            'plan' => QuickAccount::label('month'),
            'device_limit' => '150',
            'max_sessions' => (string) (int) config('ourdesk.max_active_sessions', 5),
            'order_no' => 'XY1207',
        ]);
    }

    public function edit(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        $user = User::findOrFail($id);
        $this->guardTarget($user);

        $this->resetForm();
        $this->editing = $user->id;
        $this->username = $user->username;
        $this->name = $user->name ?? '';
        $this->email = $user->email ?? '';
        $this->note = $user->note ?? '';
        $this->user_group_ids = $user->groups()->pluck('user_groups.id')->all();
        $this->is_admin = $user->is_admin;
        $this->role_id = $user->role_id;
        $this->is_active = $user->is_active;
        $this->device_limit = UserEntitlement::deviceLimit($user);
        $this->max_sessions = $user->max_sessions;
        $this->valid_from = ValidityWindow::forInput($user->valid_from);
        $this->valid_until = ValidityWindow::forInput($user->valid_until);
        $this->device_group_ids = $user->deviceGroups()->pluck('device_groups.id')->all();
        $this->showModal = true;
    }

    public function save(): void
    {
        $this->authorizeConsole('user', 'rw');

        $validated = $this->validate([
            'username' => ['required', 'string', 'max:255', Rule::unique('users', 'username')->ignore($this->editing)],
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->editing)],
            'note' => ['nullable', 'string', 'max:500'],
            'user_group_ids' => ['array'],
            'user_group_ids.*' => [Rule::exists('user_groups', 'id')],
            'is_admin' => ['boolean'],
            'role_id' => ['nullable', 'integer', Rule::exists('roles', 'id')],
            'is_active' => ['boolean'],
            'device_limit' => ['required', 'integer', 'min:0', 'max:100000'],
            'max_sessions' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'password' => [$this->editing ? 'nullable' : 'required', 'string', 'min:8'],
            'device_group_ids' => ['array'],
            'device_group_ids.*' => [Rule::exists('device_groups', 'id')],
        ]);

        $actor = auth()->user();
        $groupIds = array_map('intval', $validated['device_group_ids'] ?? []);
        $userGroupIds = array_map('intval', $validated['user_group_ids'] ?? []);
        unset($validated['device_group_ids'], $validated['user_group_ids']);

        // ---- Privilege-escalation guards for a delegated user-manager (D4) --
        // A role-holder with `user: rw` runs the same screen as a super-admin,
        // so everything that could hand out MORE authority than the actor holds
        // is stripped here. The blade hides these controls too, but that is
        // cosmetic — this block is the authority.
        if (! $actor?->is_admin) {
            // Never mint an administrator, and never assign or change a role:
            // roles are granted by super-admins only (see RoleList::mount).
            $validated['is_admin'] = false;
            unset($validated['role_id']);

            // Entitlement is an operator-level setting: a delegated
            // user-manager cannot raise quotas or move validity windows.
            unset($validated['device_limit'], $validated['max_sessions'], $validated['valid_from'], $validated['valid_until']);

            $existingDeviceGroupIds = [];
            $existingUserGroupIds = [];

            if ($this->editing) {
                $target = User::findOrFail($this->editing);
                $this->guardTarget($target);
                $existingDeviceGroupIds = $target->deviceGroups()->pluck('device_groups.id')
                    ->map(fn ($id) => (int) $id)->all();
                $existingUserGroupIds = $target->userGroupIds();
            }

            // Device-group grants can only ever be handed out from what the
            // actor can see themselves — otherwise "manage users" would be a
            // back door onto the whole fleet via Device::scopeVisibleTo.
            $groupIds = $this->mergeGrants(
                $this->grantableDeviceGroupIds($groupIds),
                $existingDeviceGroupIds,
                $this->grantableDeviceGroupIds($existingDeviceGroupIds),
            );

            // …and the same clamp on user groups, which carry folder grants of
            // their own: clamping only the direct grants would leave "add them
            // to Finance staff" as a one-click way round the line above.
            $userGroupIds = $this->mergeGrants(
                $this->grantableUserGroupIds($userGroupIds),
                $existingUserGroupIds,
                $this->grantableUserGroupIds($existingUserGroupIds),
            );
        }

        // A super-admin needs no role: is_admin already outranks every matrix,
        // and leaving a stale role_id behind would make consoleAllows ambiguous
        // if the flag were later removed.
        if ($validated['is_admin']) {
            $validated['role_id'] = null;
        }

        $validated['name'] = $validated['name'] ?? null;
        $validated['email'] = ($validated['email'] ?? '') !== '' ? $validated['email'] : null;
        $validated['note'] = ($validated['note'] ?? '') !== '' ? $validated['note'] : null;
        if (array_key_exists('device_limit', $validated)) {
            $validated['device_limit'] = (int) $validated['device_limit'];
        }
        if (array_key_exists('max_sessions', $validated)) {
            $validated['max_sessions'] = $validated['max_sessions'] === null
                ? null : (int) $validated['max_sessions'];
        }
        if (array_key_exists('valid_from', $validated)) {
            $validated['valid_from'] = ValidityWindow::toUtc($validated['valid_from'] ?? null);
        }
        if (array_key_exists('valid_until', $validated)) {
            $validated['valid_until'] = ValidityWindow::toUtc($validated['valid_until'] ?? null);
        }

        $previousRoleId = null;

        if ($this->editing) {
            // Blank password on edit = keep the current one.
            if (($validated['password'] ?? '') === '') {
                unset($validated['password']);
            }
            $user = User::findOrFail($this->editing);
            $previousRoleId = $user->role_id;
            $user->update($validated);
        } else {
            $user = User::create($validated);
        }

        // Admins see everything, so device-group grants only apply to non-admins.
        $user->deviceGroups()->sync($validated['is_admin'] ? [] : $groupIds);

        $user->groups()->sync($userGroupIds);

        // Surface a role grant in the audit trail — it is the single most
        // consequential thing this form can do.
        $roleNote = '';
        if ($previousRoleId !== $user->role_id) {
            $roleNote = ' (role: '.($user->role_id
                ? (string) Role::whereKey($user->role_id)->value('name')
                : 'standard user').')';
        }

        ConsoleAudit::record(
            $this->editing ? 'user.update' : 'user.create',
            ($this->editing ? 'Updated' : 'Created').' user '.$user->username.$roleNote,
            'user',
            $user->username,
        );

        $this->closeModal();
    }

    public function toggleActive(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        if ($id === auth()->id()) {
            return; // never lock yourself out
        }

        $user = User::findOrFail($id);
        $this->guardTarget($user);
        $user->update(['is_active' => ! $user->is_active]);

        // Disabling takes effect NOW, not at next login: revoke everything.
        if (! $user->is_active) {
            $this->revokeAllAccess($user);
        }

        ConsoleAudit::record(
            $user->is_active ? 'user.enable' : 'user.disable',
            ($user->is_active ? 'Enabled' : 'Disabled').' user '.$user->username,
            'user',
            $user->username,
        );
    }

    /**
     * Let in an account that SSO created pending approval (#123). Until this
     * runs, every sign-in it makes is turned away.
     */
    public function approveSso(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        $user = User::findOrFail($id);
        $this->guardTarget($user);
        if (! $user->isSsoPending()) {
            return;
        }
        $user->forceFill(['oidc_status' => 'active'])->save();

        ConsoleAudit::record('user.approve', 'Approved SSO user '.$user->username, 'user', $user->username);
    }

    /**
     * Admin "Reset 2FA" (PLAN B6): wipe the user's TOTP secret, flags, replay
     * pointer and recovery codes so they must re-enroll. Break-glass for a
     * locked-out operator; audited.
     */
    public function resetTwoFactor(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        $user = User::findOrFail($id);
        $this->guardTarget($user);

        if (! $user->hasTwoFactorEnabled() && $user->recoveryCodes()->doesntExist() && $user->totp_secret === null) {
            return; // nothing to reset
        }

        $user->clearTwoFactor();

        ConsoleAudit::record('user.2fa-reset', 'Reset two-factor authentication for '.$user->username, 'user', $user->username);
    }

    /** Kick a user everywhere: RustDesk clients, console sessions, remember-me. */
    public function forceLogout(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        if ($id === auth()->id()) {
            return; // use the account menu to log yourself out
        }

        $user = User::findOrFail($id);
        $this->guardTarget($user);
        $this->revokeAllAccess($user);

        ConsoleAudit::record('user.force-logout', 'Forced logout of '.$user->username, 'user', $user->username);
    }

    /** Delegates to the model so reset and force-logout cannot drift apart. */
    private function revokeAllAccess(User $user): void
    {
        $user->revokeAllAccess();
    }

    public function deleteUser(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        if ($id === auth()->id()) {
            return; // cannot delete yourself
        }

        $user = User::findOrFail($id);
        $this->guardTarget($user);
        $username = $user->username;

        // Keep the devices, just detach them from the deleted owner.
        $user->devices()->update(['user_id' => null]);
        $user->delete();

        ConsoleAudit::record('user.delete', 'Deleted user '.$username, 'user', $username);
    }

    // --- Assign devices (bulk owner reassignment) ----------------------------

    public function openAssign(int $userId): void
    {
        $this->authorizeConsole('user', 'rw');
        $this->guardTarget(User::findOrFail($userId));

        $this->assignUserId = $userId;
        $this->assignDeviceIds = [];
        $this->assignSearch = '';
        // Preselect the devices this user already owns — but only the ones the
        // actor can see, so the checkbox state matches what saveAssign will act
        // on and a device out of scope is never silently released.
        $this->assignDeviceIds = $this->assignableDevices()
            ->where('user_id', $userId)->pluck('id')->all();
        $this->showAssignModal = true;
    }

    /**
     * The devices this actor may re-own (PLAN D4).
     *
     * Ownership is row scope, and row scope never comes from a role: an actor
     * hands out only devices they can already see themselves. Without this the
     * modal both listed the whole fleet and re-owned any id posted to it, which
     * is a complete bypass of device-group access — reassign a hidden device to
     * an account you control, sign in as it, and the device is yours.
     */
    private function assignableDevices()
    {
        $actor = auth()->user();

        return $actor?->is_admin
            ? Device::query()
            : Device::query()->visibleTo($actor);
    }

    public function saveAssign(): void
    {
        $this->authorizeConsole('user', 'rw');

        $user = User::findOrFail($this->assignUserId);
        $this->guardTarget($user);

        $ids = $this->assignableDevices()
            ->whereIn('id', array_map('intval', $this->assignDeviceIds))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Only devices that are genuinely new to this user consume quota.
        $alreadyOwned = Device::where('user_id', $user->id)
            ->whereIn('id', $ids ?: [0])
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $netNew = count(array_diff($ids, $alreadyOwned));

        if (($error = UserEntitlement::assignmentError($user, $netNew)) !== null) {
            $this->addError('assignDeviceIds', $error);

            return;
        }

        // Devices to gain this owner, and this user's current devices to release
        // — the release is scoped too, or a delegated actor could orphan devices
        // they cannot see just by opening the modal and saving.
        Device::whereIn('id', $ids)->update(['user_id' => $user->id]);
        $this->assignableDevices()
            ->where('user_id', $user->id)
            ->whereNotIn('id', $ids ?: [0])
            ->update(['user_id' => null]);

        // Both updates above are query-builder writes, so no model event fired
        // and the cached strategy resolution (PLAN C2) is now stale for every
        // device that changed hands. Rebuild it.
        Strategy::recomputeAll();

        ConsoleAudit::record(
            'user.assign-devices',
            'Assigned '.count($ids).' device(s) to '.$user->username,
            'user',
            $user->username,
        );

        $this->showAssignModal = false;
    }

    public function closeAssign(): void
    {
        $this->showAssignModal = false;
        $this->reset('assignUserId', 'assignDeviceIds', 'assignSearch');
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->reset('editing', 'username', 'name', 'email', 'note', 'user_group_ids', 'is_admin', 'role_id', 'is_active', 'device_limit', 'max_sessions', 'valid_from', 'valid_until', 'password', 'device_group_ids');
        $this->resetValidation();
    }

    public function render()
    {
        $users = User::query()
            ->with(['groups', 'role'])
            ->withCount('devices')
            ->when($this->search !== '', function ($q) {
                $s = '%'.$this->search.'%';
                $q->where(function ($q) use ($s) {
                    $q->where('username', 'like', $s)
                        ->orWhere('name', 'like', $s)
                        ->orWhere('email', 'like', $s)
                        ->orWhere('note', 'like', $s);
                });
            })
            ->when($this->role === 'admin', fn ($q) => $q->where('is_admin', true))
            ->when($this->role === 'user', fn ($q) => $q->where('is_admin', false))
            ->when($this->status === 'active', fn ($q) => $q->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('oidc_status')->orWhere('oidc_status', '!=', 'pending')))
            ->when($this->status === 'pending', fn ($q) => $q->where('oidc_status', 'pending'))
            ->when($this->status === 'disabled', fn ($q) => $q->where('is_active', false))
            ->orderBy('username')
            ->paginate($this->perPage);

        // Candidate devices for the assign modal (filtered by its own search).
        $assignDevices = collect();
        if ($this->showAssignModal) {
            $assignDevices = $this->assignableDevices()
                ->when($this->assignSearch !== '', function ($q) {
                    $s = '%'.$this->assignSearch.'%';
                    $q->where(fn ($q) => $q->where('rustdesk_id', 'like', $s)
                        ->orWhere('alias', 'like', $s)
                        ->orWhere('hostname', 'like', $s));
                })
                ->orderBy('rustdesk_id')
                ->limit(200)
                ->get(['id', 'rustdesk_id', 'alias', 'hostname', 'user_id']);
        }

        return view('livewire.user-list', [
            'users' => $users,
            'roles' => Role::orderBy('name')->get(),
            // The pickers offer only what save() would actually accept from this
            // actor, so a delegated user-manager is never shown a grant that
            // would be silently dropped (or a folder name they cannot see).
            'userGroups' => $this->grantableUserGroups(),
            'deviceGroups' => $this->grantableDeviceGroups(),
            'assignDevices' => $assignDevices,
            'defaultMaxSessions' => (int) config('ourdesk.max_active_sessions', 5),
        ]);
    }
}
