<div>
    @can('manageMembers', $project)
        <form wire:submit="inviteViaLink">
            <x-application.settings-section title="Invite to this project"
                description="The invited user joins the team and opens this project only. Everyone else stays hidden.">
                <x-slot:actions>
                    @if (is_transactional_emails_enabled())
                        <x-forms.button type="button" wire:click.prevent="inviteViaEmail">
                            <x-reicon name="notifications" class="size-3.5" />
                            Send email
                        </x-forms.button>
                    @endif
                    <x-forms.button type="submit" wire:target="inviteViaLink"
                        defaultClass="button button-highlighted">
                        <x-reicon name="plus" class="size-3.5" />
                        Generate link
                    </x-forms.button>
                </x-slot:actions>

                <div class="mt-4 grid gap-4 lg:grid-cols-2">
                    <x-forms.input id="project-member-email" type="email" label="Email address"
                        placeholder="teammate@example.com" required />
                    <div class="flex items-end gap-2">
                        <div class="min-w-0 flex-1">
                            <x-forms.listbox id="project-member-preset" label="Access" :options="[
                                ['value' => 'viewer', 'label' => 'Viewer — read'],
                                ['value' => 'developer', 'label' => 'Developer — write + deploy'],
                                ['value' => 'full', 'label' => 'Full — root'],
                            ]" />
                        </div>
                        <div class="shrink-0">
                            <x-forms.button type="button" defaultClass="button button-highlighted"
                                title="{{ \App\Services\Access\MemberAccess::summary($this->editorAccess()) }}"
                                wire:click="$dispatch('open-invitation-access', { access: {{ Js::from($this->editorAccess()) }} })">
                                <x-reicon name="keys" class="size-3.5" />
                                Scopes
                            </x-forms.button>
                        </div>
                    </div>
                    <p class="text-[12px] text-neutral-500 lg:col-span-2 dark:text-fg-faint">
                        Access: <span class="text-neutral-700 dark:text-fg-dim">{{ \App\Services\Access\MemberAccess::summary($this->editorAccess()) }}</span>
                    </p>
                </div>
            </x-application.settings-section>
        </form>

        <x-application.settings-section title="Members" flush
            description="Team members with a grant on this project. Members without team-wide access can only mount Coolify directories and cannot run privileged containers.">
            <div class="overflow-x-auto">
                <div class="data-table min-w-[600px]">
                    <div class="data-table-header grid-cols-[minmax(13rem,1fr)_minmax(10rem,1fr)_4.5rem]">
                        <span>Name</span>
                        <span>Access</span>
                        <span class="text-right">Actions</span>
                    </div>
                    @forelse ($projectMembers as $member)
                        @php
                            $projectGrant = collect(\App\Services\Access\Grant::listFrom($member->pivot->access))
                                ->map(fn ($grant) => $grant->toArray())
                                ->firstWhere(['scope' => 'project', 'uuid' => $project->uuid]);
                        @endphp
                        <div wire:key="project-member-{{ $member->id }}"
                            class="data-table-row grid-cols-[minmax(13rem,1fr)_minmax(10rem,1fr)_4.5rem] border-b border-neutral-200 last:border-b-0 dark:border-white/[0.07]">
                            <div class="min-w-0">
                                <div class="truncate text-[12px] font-medium text-black dark:text-fg">{{ $member->name }}</div>
                                <div class="truncate text-[11px] text-neutral-500 dark:text-fg-dim">{{ $member->email }}</div>
                            </div>
                            <div class="min-w-0 text-[12px] text-neutral-500 dark:text-fg-dim">
                                {{ collect($projectGrant['levels'] ?? [])->map(fn (string $level) => Str::of($level)->replace(':', ' · ')->title())->implode(' + ') }}
                            </div>
                            <div class="flex justify-end">
                                <x-modal-confirmation title="Remove from project?"
                                    submitAction="removeMember({{ $member->id }})"
                                    :actions="['{{ $member->name }}' . ' loses the access to this project. The other grants of the member stay.']"
                                    :confirmWithText="false" :confirmWithPassword="false"
                                    step2ButtonText="Remove member">
                                    <x-slot:trigger>
                                        <button type="button"
                                            class="icon-button shrink-0 text-red-500 hover:text-red-600 dark:text-red-400 dark:hover:text-red-300"
                                            title="Remove from project" aria-label="Remove {{ $member->name }} from {{ $project->name }}">
                                            <x-reicon name="trash" class="size-3.5" />
                                        </button>
                                    </x-slot:trigger>
                                </x-modal-confirmation>
                            </div>
                        </div>
                    @empty
                        <div class="px-4 py-6">
                            <x-empty size="sm" title="No project members yet"
                                description="Invite a user by email or with a link. They see this project only." />
                        </div>
                    @endforelse
                </div>
            </div>
        </x-application.settings-section>

        @if ($invitations->count() > 0)
            <x-application.settings-section title="Pending invitations"
                description="Invitation links for this project that have not been accepted yet." flush>
                <div class="overflow-x-auto">
                    <div class="data-table min-w-[600px]">
                        <div class="data-table-header grid-cols-[minmax(13rem,1fr)_7rem_4rem_4.5rem]">
                            <span>Email</span>
                            <span>Method</span>
                            <span>Link</span>
                            <span class="text-right">Actions</span>
                        </div>
                        @foreach ($invitations as $invite)
                            <div wire:key="project-invitation-{{ $invite->id }}"
                                class="data-table-row grid-cols-[minmax(13rem,1fr)_7rem_4rem_4.5rem] border-b border-neutral-200 last:border-b-0 dark:border-white/[0.07]">
                                <div class="min-w-0">
                                    <div class="truncate text-[12px] font-medium text-black dark:text-fg">{{ $invite->email }}</div>
                                    @if ($invite->role === 'member')
                                        @php $accessSummary = \App\Services\Access\MemberAccess::summary($invite->access); @endphp
                                        <div class="truncate text-[11px] text-neutral-400 dark:text-fg-faint" title="{{ $accessSummary }}">
                                            {{ $accessSummary }}
                                        </div>
                                    @endif
                                </div>
                                <div class="text-[12px] capitalize text-neutral-500 dark:text-fg-dim">{{ $invite->via }}</div>
                                <div class="flex items-center">
                                    <x-copy-button :value="$invite->link" label="Copy invitation link" />
                                </div>
                                <div class="flex justify-end">
                                    <x-modal-confirmation title="Revoke invitation?"
                                        submitAction="revokeInvitation({{ $invite->id }})"
                                        :actions="['The invitation link for ' . $invite->email . ' stops working.']"
                                        :confirmWithText="false" :confirmWithPassword="false"
                                        step2ButtonText="Revoke invitation">
                                        <x-slot:trigger>
                                            <button type="button"
                                                class="icon-button shrink-0 text-red-500 hover:text-red-600 dark:text-red-400 dark:hover:text-red-300"
                                                title="Revoke invitation" aria-label="Revoke invitation for {{ $invite->email }}">
                                                <x-reicon name="trash" class="size-3.5" />
                                            </button>
                                        </x-slot:trigger>
                                    </x-modal-confirmation>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </x-application.settings-section>
        @endif

        <livewire:team.member.access />
    @endcan
</div>