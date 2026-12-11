<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('recurring:process')->daily();
Schedule::command('sanctum:prune-expired --hours=24')->daily();
