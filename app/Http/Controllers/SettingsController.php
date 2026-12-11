<?php

namespace App\Http\Controllers;

class SettingsController extends Controller
{
    /**
     * Show the settings hub with links to the application's configuration pages.
     */
    public function index()
    {
        return view('settings.index');
    }
}
