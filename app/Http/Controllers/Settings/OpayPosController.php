<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class OpayPosController extends Controller
{
    public function index()
    {
        return setPageContent('settings.opay_pos.index');
    }

    public function listAll()
    {
        // Handled by Livewire
    }

    public function create()
    {
    }

    public function toggle($id)
    {
    }

    public function update(Request $request, $id)
    {
    }
}
