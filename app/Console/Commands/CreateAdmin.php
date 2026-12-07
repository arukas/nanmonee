<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserOperation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class CreateAdmin extends Command
{
    protected $signature = 'app:admin {username} {--name=管理员} {--reset-password : 重置已有管理员密码并恢复访问}';

    protected $description = '创建或恢复管理员账号，密码仅通过隐藏输入读取';

    public function handle(): int
    {
        $username = $this->argument('username');
        $user = User::where('username', $username)->first();

        if ($user && (!$user->is_admin || !$this->option('reset-password'))) {
            $this->error('账号已存在。仅可使用 --reset-password 恢复已有管理员，普通成员不能升级为管理员。');

            return self::FAILURE;
        }

        $data = [
            'username' => $username,
            'name' => $this->option('name'),
            'password' => $this->secret('管理员密码'),
            'password_confirmation' => $this->secret('确认密码'),
        ];
        $validator = Validator::make(
            $data,
            [
                'username' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_.-]{2,31}\z/'],
                'name' => ['required', 'string', 'max:50'],
                'password' => ['required', 'confirmed', Password::defaults()],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $data['password'] = Hash::make($data['password']);

        DB::transaction(
            static function () use ($user, $username, $data): void {
                if ($user) {
                    DB::table('users')->where('id', $user->id)->update(['id' => DB::raw('id')]);
                    $user->refresh();
                    $before = UserOperation::snapshot($user);
                    $user->increment('auth_version', 1, [
                        'password' => $data['password'],
                        'is_active' => true,
                        'must_change_password' => false,
                        'remember_token' => Str::random(60),
                    ]);
                    UserOperation::record($user->refresh(), null, 'admin_recovered', $before);
                } else {
                    $admin = new User()->forceFill([
                        'username' => $username,
                        'name' => $data['name'],
                        'password' => $data['password'],
                        'is_admin' => true,
                        'is_active' => true,
                        'must_change_password' => false,
                    ]);
                    $admin->save();
                    UserOperation::record($admin->refresh(), null, 'admin_created', null);
                }
            },
            5
        );

        $this->info($user ? '管理员已恢复，旧登录已失效。' : '管理员已创建。');

        return self::SUCCESS;
    }
}
