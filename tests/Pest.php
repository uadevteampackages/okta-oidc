<?php

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Ua\LaravelOktaOidc\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');

function makeRequest(Application $app): Request
{
    $request = Request::create('/callback');
    $request->setLaravelSession($app['session.store']);

    return $request;
}

function makeOidcUser(
    ?string $name = null,
    ?string $email = null,
    string|int|null $id = null,
    array $raw = [],
): object {
    return new class ($name, $email, $id, $raw) {
        public function __construct(
            private readonly ?string $name,
            private readonly ?string $email,
            private readonly string|int|null $id,
            private readonly array $raw,
        ) {}

        public function getName(): ?string
        {
            return $this->name;
        }

        public function getEmail(): ?string
        {
            return $this->email;
        }

        public function getId(): string|int|null
        {
            return $this->id;
        }

        public function getRaw(): array
        {
            return $this->raw;
        }
    };
}

/**
 * Make the Okta driver return a signed-in user without contacting Okta.
 */
function fakeOktaCallback(int $expiresIn = 3600): void
{
    $user = (new SocialiteUser)
        ->setRaw(['preferred_username' => 'JDoe@example.edu'])
        ->map(['id' => '00u1', 'name' => 'Jane Doe', 'email' => 'jdoe@example.edu', 'id_token' => 'fake-id-token'])
        ->setExpiresIn($expiresIn);

    $provider = Mockery::mock(AbstractProvider::class);
    $provider->shouldReceive('scopes')->andReturnSelf();
    $provider->shouldReceive('user')->andReturn($user);

    Socialite::shouldReceive('driver')->andReturn($provider);
}
