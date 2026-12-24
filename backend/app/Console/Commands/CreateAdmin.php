<?php

namespace App\Console\Commands;

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Creates an admin account from the command line. It is how a real server gets its first admin:
 * nobody can register as an admin, and the demo accounts are off in production.
 */
class CreateAdmin extends Command
{
    protected $signature = 'hiresense:create-admin
        {--name= : The admin’s name}
        {--email= : The email they sign in with}';

    protected $description = 'Create an admin account (how a real server gets its first admin)';

    public function handle(): int
    {
        $name = trim((string) ($this->option('name') ?? $this->ask('Name')));
        $email = mb_strtolower(trim((string) ($this->option('email') ?? $this->ask('Email'))));

        $details = Validator::make(compact('name', 'email'), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
        ]);
        if ($details->fails()) {
            foreach ($details->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $password = $this->input->isInteractive()
            ? (string) $this->secret('Password (at least 12 characters; leave empty to generate one)')
            : '';
        $generated = $password === '';
        if ($generated) {
            $password = Str::password(24, symbols: false);
        } elseif (Validator::make(['password' => $password], ['password' => [Password::min(12)]])->fails()) {
            $this->error('The password must be at least 12 characters.');

            return self::FAILURE;
        }

        $admin = new User;
        $admin->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => $password, // hashed by the model's cast
            'role' => Role::Admin,
            'status' => 'active',
            'email_verified_at' => now(),
        ])->save();

        Audit::fromCommand('hiresense:create-admin');
        Audit::record(AuditAction::AdminCreated, $admin);

        $this->info("Admin account created for {$email}.");
        if ($generated) {
            $this->line("Password: {$password}");
            $this->warn('This is the only time it is shown. Store it in a password manager now.');
        }

        return self::SUCCESS;
    }
}
