<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('fiscal-years:activate')->daily()->timezone('Asia/Karachi');
