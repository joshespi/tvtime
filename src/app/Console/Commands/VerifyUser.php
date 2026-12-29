<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('app:verify-user {email : The address on the account}')]
#[Description("Confirm someone's email address by hand, when the message won't reach them")]
class VerifyUser extends Command
{
    public function handle(): int
    {
        // Addresses are stored in lower case (see the signup validation).
        $email = Str::lower(trim($this->argument('email')));
        $user = User::firstWhere('email', $email);

        if (! $user) {
            $this->error("No account uses {$email}.");

            return self::FAILURE;
        }

        if ($user->hasVerifiedEmail()) {
            $this->info("{$email} is already confirmed.");

            return self::SUCCESS;
        }

        $user->markEmailAsVerified();

        $this->info("Confirmed {$email}.");

        return self::SUCCESS;
    }
}
