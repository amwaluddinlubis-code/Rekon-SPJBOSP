<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;

class RkasPlanController extends Controller
{
    public function __invoke(): View
    {
        return view('rkas-plan.index');
    }
}
