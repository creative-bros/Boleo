<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateAdministrator extends Command
{
    protected $signature = 'security:create-admin {email} {--name=Administrador Boleo} {--reset-password : Reset an existing administrator password}';

    protected $description = 'Create an administrator with an interactively supplied password';

    public function handle(): int
    {
        $existing = $this->option('reset-password')
            ? User::where('email', $this->argument('email'))->where('role', 'admin')->first()
            : null;
        if ($this->option('reset-password') && ! $existing) {
            $this->error('No existe un administrador con ese correo.');

            return self::FAILURE;
        }
        $data = [
            'email' => $this->argument('email'),
            'name' => $this->option('name'),
            'password' => $this->secret('Contraseña (mínimo 12 caracteres)'),
            'password_confirmation' => $this->secret('Confirma la contraseña'),
        ];
        $validator = Validator::make($data, [
            'email' => ['required', 'email', 'max:255', ...($existing ? [] : ['unique:users,email'])],
            'name' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }
        $attributes = [
            'email' => $data['email'],
            'name' => $data['name'],
            'role' => 'admin',
            'password' => Hash::make($data['password']),
            'access_approved_at' => now(),
        ];
        if ($existing) {
            $existing->forceFill([
                'password' => $attributes['password'],
                'access_approved_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();
            DB::table('sessions')->where('user_id', $existing->id)->delete();
        } else {
            User::create($attributes);
        }
        $this->info($existing ? 'Contraseña administrativa actualizada.' : 'Administrador creado.');

        return self::SUCCESS;
    }
}
