<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class AccountingTestUserSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment('local')) {
            throw new RuntimeException(
                'This seeder is restricted to local development.'
            );
        }

        DB::connection('mariadb')->transaction(function () {
            $role = Role::query()
                ->where('code', 'accounting')
                ->firstOrFail();

            $username = 'accounting.test';

            if (
                User::query()
                    ->where('username', $username)
                    ->exists()
            ) {
                $this->command->warn(
                    'Accounting test account already exists.'
                );

                return;
            }

            $password = Str::password(20);

            $user = new User();

            $user->name = 'Accounting Test User';
            $user->username = $username;
            $user->email = 'accounting.test@example.test';
            $user->password = Hash::make($password);
            $user->is_active = true;
            $user->must_change_password = true;

            $user->save();

            $user->roles()->sync([$role->id]);

            $this->command->info(
                'Accounting test account created.'
            );

            $this->command->table(
                ['Field', 'Value'],
                [
                    ['Username', $username],
                    ['Temporary Password', $password],
                    ['Role', 'accounting'],
                    ['Active', 'Yes'],
                    ['Must Change Password', 'Yes'],
                ]
            );
        });
    }
}