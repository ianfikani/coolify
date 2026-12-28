<script lang="ts">
    // livewire/project/edit.blade.php (Livewire\Project\Edit) with livewire/project/delete-project.blade.php
    // (App\Http\Controllers\Web\Project\ProjectEditController). Like Livewire, a failed save is an error toast.
    import { router } from '@inertiajs/svelte';
    import type { RequestPayload } from '@inertiajs/core';
    import { untrack } from 'svelte';
    import { squareAvatar } from '@/components/profile/avatar';
    import AccessEditor, { type AccessEditorData, type AccessLevelInfo, type AccessRow } from '@/components/team/AccessEditor.svelte';
    import { postTeam } from '@/components/team/request';
    import Button from '@/components/ui/Button.svelte';
    import Input from '@/components/ui/Input.svelte';
    import Listbox from '@/components/ui/Listbox.svelte';
    import ModalConfirmation from '@/components/ui/ModalConfirmation.svelte';
    import Reicon from '@/components/ui/Reicon.svelte';
    import UnsavedBar from '@/components/ui/UnsavedBar.svelte';
    import { submitConfirmation } from '@/lib/confirmation';

    type Fields = { name: string; description: string | null };
    type Grant = { scope: string; uuid: string | null; levels: string[] };
    type MemberRow = { id: number; name: string; email: string; avatarUrl: string | null; initial: string; accessSummary: string };
    type InvitationRow = { id: number; email: string; via: string; accessSummary: string; link: string | null };
    /** The `members` prop of the page (ProjectEditController::members()). */
    type MembersData = {
        members: MemberRow[];
        invitations: InvitationRow[];
        invite: { rows: AccessRow[]; summary: string; emailEnabled: boolean };
        presetSummaries: Record<string, string>;
        accessEditor: AccessEditorData;
        urls: { invite: string; access: string; revoke: string; remove: string };
    };

    let { project, values, urls, members }: {
        project: Fields & { uuid: string; iconUrl: string | null };
        /** The submitted values after a failed save (the Livewire properties keep them). */
        values: Partial<Record<keyof Fields, unknown>> | null;
        urls: { update: string; icon: string; destroy: string };
        /** The members section (Livewire\Project\Members); null when the user does not manage the members. */
        members: MembersData | null;
    } = $props();

    const fieldsOf = (source: Fields): Fields => ({ name: source.name, description: source.description });
    // The form, and the values that the server has (the Livewire snapshot that wire:dirty compares with).
    // svelte-ignore state_referenced_locally
    let form = $state(fieldsOf(project));
    // svelte-ignore state_referenced_locally
    let synced = $state({ ...form });
    // wire:loading.attr="disabled" of x-forms.input: the fields are disabled while a request runs.
    let busy = $state(false);
    const isDirty = (field: keyof Fields): boolean => (form[field] ?? '') !== (synced[field] ?? '');
    const dirty = $derived(isDirty('name') || isDirty('description'));

    // svelte-ignore state_referenced_locally
    let lastProject = project;
    // svelte-ignore state_referenced_locally
    let lastValues = values;
    $effect.pre(() => {
        if (project === lastProject && values === lastValues) {
            return;
        }
        lastProject = project;
        lastValues = values;
        const next = untrack(() => (values ? { ...form, ...normalize(values) } : fieldsOf(project)));
        form = next;
        synced = { ...next };
    });

    function normalize(input: Partial<Record<keyof Fields, unknown>>): Partial<Fields> {
        const result: Partial<Fields> = {};
        if (typeof input.name === 'string') {
            result.name = input.name;
        }
        if (input.description === null || typeof input.description === 'string') {
            result.description = input.description;
        }
        return result;
    }

    function send(method: 'post' | 'delete', url: string, data: RequestPayload, forceFormData = false, onFinish: () => void = () => {}): void {
        busy = true;
        synced = { ...form };
        const options = { preserveScroll: true, preserveState: true, forceFormData, onFinish: () => { busy = false; onFinish(); } };
        if (method === 'delete') {
            router.delete(url, { ...options, data });
        } else {
            router.post(url, data, options);
        }
    }

    function submit(): void {
        send('post', urls.update, { ...form });
    }

    // Icon: the browser crops and compresses the picture (the Alpine prepareIcon() of the Blade view).
    let iconInput = $state<HTMLInputElement>();
    let processing = $state(false);
    let uploadError = $state<string | null>(null);

    async function prepareIcon(event: Event & { currentTarget: HTMLInputElement }): Promise<void> {
        const target = event.currentTarget;
        const file = target.files?.[0];
        if (!file) {
            return;
        }
        processing = true;
        uploadError = null;
        try {
            const compressed = await squareAvatar(file, 'project-icon.jpg');
            router.post(urls.icon, { icon: compressed }, {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onError: () => (uploadError = 'The image could not be uploaded.'),
                onNetworkError: () => {
                    uploadError = 'The image could not be uploaded.';
                },
                onFinish: () => (processing = false),
            });
        } catch {
            processing = false;
            uploadError = 'The image could not be processed in this browser.';
        }
        target.value = '';
    }

    function removeIcon(): void {
        send('delete', urls.icon, {});
    }

    // Members of the project (Livewire\Project\Members): the invite form with its access editor, the pending
    // invitations, and the members with a grant on the project.
    let inviteEmail = $state('');
    let invitePreset = $state('developer');
    // svelte-ignore state_referenced_locally (the initial values of mount())
    let inviteRows = $state<AccessRow[]>(members?.invite.rows ?? []);
    // svelte-ignore state_referenced_locally
    let inviteGrants = $state<Grant[]>(members ? grantsOf(members.accessEditor.levels, members.invite.rows) : []);
    // svelte-ignore state_referenced_locally
    let inviteSummary = $state(members?.invite.summary ?? '');
    let inviting = $state<'link' | 'email' | null>(null);
    let editorOpen = $state(false);

    function grantsOf(levels: AccessLevelInfo[], rows: AccessRow[]): Grant[] {
        return rows.flatMap((row) => row.targets.map((target) => ({
            scope: target === 'team' ? 'team' : target.slice(0, target.indexOf(':')),
            uuid: target === 'team' ? null : target.slice(target.indexOf(':') + 1),
            levels: levels.filter((level) => row.levels[level.name]).map((level) => level.name),
        })));
    }

    function applyPreset(preset: string): void {
        invitePreset = preset;
        if (!members) {
            return;
        }
        const row = members.accessEditor.presets[preset];
        inviteRows = row ? [row] : [];
        inviteGrants = grantsOf(members.accessEditor.levels, inviteRows);
        inviteSummary = members.presetSummaries[preset] ?? '';
    }

    // The save of the access editor of the invite form: the endpoint checks the rows and answers the grants
    // and the summary, or the field errors, which the editor shows.
    async function saveProjectAccess(rows: AccessRow[]): Promise<Record<string, string[]> | null> {
        if (!members) {
            return null;
        }
        const { ok, status, body } = await postTeam<{ access: Grant[]; summary: string; rows: AccessRow[] }>(members.urls.access, { grants: rows });
        if (status === 422 && body.errors) {
            return body.errors;
        }
        if (ok) {
            inviteGrants = body.access;
            inviteSummary = body.summary;
            inviteRows = body.rows;
            return null;
        }
        return {};
    }

    async function sendInvite(via: 'link' | 'email'): Promise<void> {
        if (!members) {
            return;
        }
        inviting = via;
        try {
            const { ok, body } = await postTeam(members.urls.invite, { email: inviteEmail, preset: invitePreset, access: inviteGrants, via });
            if (ok && body.toast?.type === 'success') {
                inviteEmail = inviteEmail.toLowerCase();
                router.reload();
            }
        } finally {
            inviting = null;
        }
    }

    function revokeInvitation(invitation: InvitationRow): Promise<unknown> {
        if (!members) {
            return Promise.resolve(undefined);
        }

        return submitConfirmation(members.urls.revoke, { password: '', selectedActions: [] }, { data: { invitationId: invitation.id } });
    }

    function removeMember(member: MemberRow): Promise<unknown> {
        if (!members) {
            return Promise.resolve(undefined);
        }

        return submitConfirmation(members.urls.remove, { password: '', selectedActions: [] }, { data: { memberId: member.id } });
    }
</script>

<div>
    <div class="w-full max-w-none">
        <header class="mb-5">
            <h1 class="truncate text-[24px]! leading-7! font-semibold! tracking-tight!">{project.name}</h1>
            <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">Project settings</p>
        </header>

        <div class="flex flex-col gap-6">
        <form onsubmit={(event) => { event.preventDefault(); submit(); }}>
            <UnsavedBar {dirty} saving={busy} onsave={submit} />
            <section class="application-settings-section">
                <div class="application-settings-section-header">
                    <div>
                        <h2>Project details</h2>
                        <p>Icon, name, and description shown across the dashboard.</p>
                    </div>
                </div>
                <div class="application-settings-section-body grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <div class="mb-2 text-sm font-medium leading-4">Icon</div>
                        <div class="flex items-center gap-4">
                            <div class="flex size-16 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-neutral-200 text-neutral-700 dark:bg-white/[0.1] dark:text-fg">
                                {#if project.iconUrl}
                                    <img src={project.iconUrl}
                                        alt="{project.name} icon" class="h-full w-full object-cover">
                                {:else}
                                    <Reicon name="projects" class="size-6" />
                                {/if}
                            </div>
                            <div class="flex min-w-0 flex-1 flex-col gap-2">
                                <div class="flex flex-wrap gap-2">
                                    <input bind:this={iconInput} type="file" onchange={prepareIcon}
                                        accept="image/jpeg,image/png,image/webp" class="hidden">
                                    <Button onclick={() => iconInput?.click()} disabled={processing}>
                                        <span>{processing ? 'Uploading…' : 'Browse…'}</span>
                                    </Button>
                                    {#if project.iconUrl}
                                        <Button onclick={removeIcon} disabled={processing} isError>Remove</Button>
                                    {/if}
                                </div>
                                <p class="text-xs text-neutral-500 dark:text-fg-dim">JPG, PNG, or WebP. Shown in the projects list.</p>
                                {#if uploadError}
                                    <p class="text-xs text-red-500">{uploadError}</p>
                                {/if}
                            </div>
                        </div>
                    </div>
                    <Input label="Name" id="name" disabled={busy} bind:value={form.name} dirty={isDirty('name')} />
                    <Input label="Description" id="description" disabled={busy} bind:value={form.description} dirty={isDirty('description')} />
                </div>
            </section>
        </form>

        {#if members}
            <section class="application-settings-section">
                <div class="application-settings-section-header">
                    <div>
                        <h2>Members</h2>
                        <p>Invite a user to this project. They join the team with access to this project only.</p>
                    </div>
                </div>
                <div class="application-settings-section-body flex flex-col gap-6">
                    <div class="flex flex-col gap-3">
                        <div class="text-sm font-medium leading-4">Invite to this project</div>
                        <div class="flex flex-wrap items-end gap-3">
                            <div class="min-w-56 flex-1">
                                <Input label="Email" id="invite-email" type="email" placeholder="name@example.com"
                                    disabled={inviting !== null} bind:value={inviteEmail} />
                            </div>
                            <div class="w-44">
                                <Listbox id="invite-preset" label="Access" value={invitePreset} onchange={applyPreset} options={[
                                    { value: 'viewer', label: 'Viewer' },
                                    { value: 'developer', label: 'Developer' },
                                    { value: 'full', label: 'Full access' },
                                ]} />
                            </div>
                            <Button title={inviteSummary} onclick={() => (editorOpen = true)}>Access…</Button>
                            {#if members.invite.emailEnabled}
                                <Button class="button-highlighted" disabled={inviting !== null || inviteEmail === ''}
                                    onclick={() => sendInvite('email')}>
                                    <span>{inviting === 'email' ? 'Sending…' : 'Invite via email'}</span>
                                </Button>
                            {/if}
                            <Button disabled={inviting !== null || inviteEmail === ''} onclick={() => sendInvite('link')}>
                                <span>{inviting === 'link' ? 'Generating…' : 'Invite via link'}</span>
                            </Button>
                        </div>
                        <p class="text-xs text-neutral-500 dark:text-fg-dim">{inviteSummary}</p>
                    </div>

                    {#if members.invitations.length > 0}
                        <div class="flex flex-col gap-2">
                            <div class="text-sm font-medium leading-4">Pending invitations</div>
                            {#each members.invitations as invitation (invitation.id)}
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-neutral-200 px-3 py-2 dark:border-white/[0.08]">
                                    <div class="flex min-w-0 flex-col">
                                        <span class="truncate text-sm">{invitation.email}</span>
                                        <span class="text-xs text-neutral-500 dark:text-fg-dim">{invitation.via} · {invitation.accessSummary}</span>
                                    </div>
                                    <ModalConfirmation title="Revoke invitation?" buttonTitle="Revoke" isErrorButton
                                        step2ButtonText="Revoke invitation"
                                        onsubmit={(payload) => submitConfirmation(members.urls.revoke, payload, { data: { invitationId: invitation.id } })} />
                                </div>
                            {/each}
                        </div>
                    {/if}

                    <div class="flex flex-col gap-2">
                        <div class="text-sm font-medium leading-4">Members with access</div>
                        {#if members.members.length === 0}
                            <p class="text-xs text-neutral-500 dark:text-fg-dim">Nobody has access to this project yet.</p>
                        {/if}
                        {#each members.members as member (member.id)}
                            <div class="flex items-center justify-between gap-3 rounded-lg border border-neutral-200 px-3 py-2 dark:border-white/[0.08]">
                                <div class="flex min-w-0 items-center gap-3">
                                    {#if member.avatarUrl}
                                        <img src={member.avatarUrl} alt={member.name} class="size-8 shrink-0 rounded-full">
                                    {:else}
                                        <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-neutral-200 text-xs font-medium dark:bg-white/[0.1]">
                                            {member.initial}
                                        </span>
                                    {/if}
                                    <div class="flex min-w-0 flex-col">
                                        <span class="truncate text-sm">{member.name}</span>
                                        <span class="truncate text-xs text-neutral-500 dark:text-fg-dim">{member.email} · {member.accessSummary}</span>
                                    </div>
                                </div>
                                <ModalConfirmation title="Remove from project?" buttonTitle="Remove" isErrorButton
                                    step2ButtonText="Remove member"
                                    onsubmit={(payload) => submitConfirmation(members.urls.remove, payload, { data: { memberId: member.id } })} />
                            </div>
                        {/each}
                    </div>
                </div>
            </section>
        {/if}

        <section
            class="overflow-hidden rounded-[10px] border border-red-300 bg-red-50/80 dark:border-red-500/25 dark:bg-red-500/[0.06]">
            <div class="flex items-start justify-between gap-4 px-5 py-4">
                <div>
                    <h2 class="text-sm font-semibold text-red-800 dark:text-red-300">Delete project</h2>
                    <p class="mt-1 max-w-2xl text-sm text-red-700/80 dark:text-red-200/70">
                        Empty the project before permanently deleting it.
                    </p>
                </div>
                <ModalConfirmation title="Confirm Project Deletion?" buttonTitle="Delete Project" isErrorButton
                    actions={['This will delete the selected project', 'All Environments inside the project will be deleted as well.']}
                    confirmationLabel="Please confirm the execution of the actions by entering the Project Name below"
                    shortConfirmationLabel="Project Name" confirmationText={project.name} confirmWithPassword={false}
                    step2ButtonText="Permanently Delete"
                    onsubmit={(payload) => submitConfirmation(urls.destroy, payload, { method: 'DELETE' })} />
            </div>
        </section>
        </div>

        {#if members}
            <AccessEditor editor={members.accessEditor} title="Access for the invited member"
                subtitle="The member gets access to this project when they accept the invitation."
                forInvitation={true} initialRows={inviteRows} canSave={true} bind:open={editorOpen}
                onsave={saveProjectAccess} />
        {/if}
    </div>
</div>
