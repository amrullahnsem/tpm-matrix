<?php

namespace App\Http\Controllers;

use App\Services\TaskBoard;

class TaskController extends Controller
{
    public function index(TaskBoard $board)
    {
        return view('tasks', $board->forUser(tpm_user()) + ['today' => today()]);
    }
}
