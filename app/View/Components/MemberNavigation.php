<?php

namespace App\View\Components;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\Component;
use Illuminate\View\View;

class MemberNavigation extends Component
{
    protected $except = ['context'];

    public function __construct(public User $member)
    {
    }

    public static function context(Request $request): array
    {
        $query = $request->query('q');
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

        return array_filter([
            'q' => is_string($query) && $query !== '' && mb_strlen($query) <= 50 ? $query : null,
            'page' => $page ?: null,
        ], fn ($value) => $value !== null);
    }

    public function render(): View
    {
        return view('components.member-navigation', ['context' => self::context(request())]);
    }
}
