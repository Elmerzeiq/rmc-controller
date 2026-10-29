<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class AdminMiddleware {
 public function handle(Request $request,Closure $next) { abort_unless($request->user()?->is_active&&$request->user()->hasRole('Admin'),403,'Hanya Admin yang dapat mengelola pengguna dan role.');return $next($request); }
}

