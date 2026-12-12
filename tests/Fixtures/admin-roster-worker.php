<?php

use App\Http\Controllers\Admin\UserController;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_starts_with(config('database.connections.mongodb.database'), 'shop_hoatuoi_test')) {
    throw new RuntimeException('A test database is required.');
}

[, $actor, $target, $start] = $argv;
Auth::setUser(User::findOrFail($actor));
$user = User::findOrFail($target);
usleep(max(0, (int) (($start - microtime(true)) * 1000000)));
try {
    echo app(UserController::class)->toggleActive(request(), $user)->getStatusCode();
} catch (HttpException $exception) {
    echo $exception->getStatusCode();
}
