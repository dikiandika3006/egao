<?php

use App\Livewire\BranchSwitcher;
use App\Models\Doctor;
use App\Models\User;
use Livewire\Livewire;

/*
 * 2 Des 2026: slip gaji tidak tampil di menu profil; Owner yang mencetak & mengirim slip dari menu Gaji.
 */

beforeEach(function () {
    $this->seed();
    $this->doctor = Doctor::whereNotNull('user_id')->firstOrFail();
    $this->actingAs(User::findOrFail($this->doctor->user_id));
});

it('tidak menampilkan "Slip gaji saya" di menu profil', function () {
    Livewire::test(BranchSwitcher::class)
        ->assertDontSee('Slip gaji saya');
});
