<?php

namespace App\Livewire;

use App\Enums\Role;
use App\Support\BranchContext;
use Livewire\Component;

/**
 * Pemilih cabang & peran di topbar (FR-AUT-03). Mengganti pilihan memuat ulang halaman aktif.
 */
class BranchSwitcher extends Component
{
    public bool $compact = false;

    public function switchBranch(string $branch, BranchContext $context)
    {
        $context->set($context->role(), $branch);

        return $this->redirect(url()->previous(route('dashboard')), navigate: true);
    }

    public function switchRole(string $role, BranchContext $context)
    {
        $role = Role::from($role);
        $branch = $context->isAll() && $role !== Role::Owner
            ? $context->options()->first()->id
            : ($context->isAll() ? BranchContext::ALL : $context->id());

        $context->set($role, $branch);

        return $this->redirectRoute('dashboard', navigate: true);
    }

    public function render(BranchContext $context)
    {
        // Slip gaji tidak lagi tampil di menu profil (2 Des 2026): Owner mencetak & mengirim dari menu Gaji.
        return view('livewire.branch-switcher', [
            'context' => $context,
            'branches' => $context->options(),
            'roles' => auth()->user()->roleList(),
        ]);
    }
}
