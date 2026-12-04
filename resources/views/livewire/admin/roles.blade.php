<?php

use App\Enums\Permission;
use App\Enums\Role;
use App\Livewire\Concerns\AdminOnly;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role as RoleModel;

new #[Title('Rôles et droits')] class extends Component {
    use AdminOnly;

    /** Droits accordés, par rôle : [rôle => [droit => bool]]. L'administrateur n'y figure pas : il a tout. */
    #[Computed]
    public function grants(): array
    {
        $models = RoleModel::with('permissions:id,name')->where('guard_name', 'web')->get()->keyBy('name');

        return collect(Role::cases())
            ->reject(fn (Role $role) => $role === Role::Admin)
            ->mapWithKeys(fn (Role $role) => [$role->value => collect(Permission::cases())->mapWithKeys(
                fn (Permission $p) => [$p->value => (bool) $models->get($role->value)?->permissions->contains('name', $p->value)],
            )->all()])
            ->all();
    }

    public function toggle(string $role, string $permission): void
    {
        $role = Role::from($role);
        $permission = Permission::from($permission);
        abort_if($role === Role::Admin, 422);

        PermissionModel::findOrCreate($permission->value, 'web');
        $model = RoleModel::findOrCreate($role->value, 'web');
        $granted = ! $model->hasPermissionTo($permission->value);
        $granted ? $model->givePermissionTo($permission->value) : $model->revokePermissionTo($permission->value);

        unset($this->grants);
        Flux::toast(($granted ? 'Droit accordé : ' : 'Droit retiré : ')."{$role->label()} — {$permission->label()}.", variant: 'success');
    }
}; ?>

<div class="flex flex-col gap-6">
    <div>
        <flux:heading size="xl" level="1">Rôles et droits</flux:heading>
        <flux:text class="mt-1">Les changements s'appliquent immédiatement à tous les comptes du rôle. L'administrateur a tous les droits.</flux:text>
    </div>

    <dl class="max-w-3xl space-y-2 text-sm">
        @foreach (Permission::cases() as $permission)
            <div>
                <dt class="font-medium text-zinc-800 dark:text-white">{{ $permission->label() }}</dt>
                <dd class="text-zinc-600 dark:text-zinc-400">{{ $permission->description() }}</dd>
            </div>
        @endforeach
    </dl>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>Rôle</flux:table.column>
            @foreach (Permission::cases() as $permission)
                <flux:table.column>{{ $permission->label() }}</flux:table.column>
            @endforeach
        </flux:table.columns>
        <flux:table.rows>
            @foreach ($this->grants as $role => $permissions)
                <flux:table.row :key="$role">
                    <flux:table.cell class="font-medium text-zinc-800 dark:text-white">{{ Role::from($role)->label() }}</flux:table.cell>
                    @foreach ($permissions as $permission => $granted)
                        <flux:table.cell>
                            <flux:switch :checked="$granted" wire:click="toggle('{{ $role }}', '{{ $permission }}')"
                                :aria-label="Permission::from($permission)->label().' — '.Role::from($role)->label()" />
                        </flux:table.cell>
                    @endforeach
                </flux:table.row>
            @endforeach
            <flux:table.row>
                <flux:table.cell class="font-medium text-zinc-800 dark:text-white">{{ Role::Admin->label() }}</flux:table.cell>
                @foreach (Permission::cases() as $permission)
                    <flux:table.cell><flux:badge size="sm" color="zinc">Toujours</flux:badge></flux:table.cell>
                @endforeach
            </flux:table.row>
        </flux:table.rows>
    </flux:table>
</div>
