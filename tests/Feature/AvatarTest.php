<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserAvatar;
use App\Services\SignedInAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AvatarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['webmail.provider' => 'mock', 'webmail.domain' => 'webmail.test']);
    }

    public function test_a_cropped_photo_is_stored_versioned_and_shown_only_to_its_owner(): void
    {
        $user = User::factory()->create(['email' => 'photo@webmail.test']);
        $other = User::factory()->create(['email' => 'other@webmail.test']);

        $this->actingAs($user)->post('/settings/profile/photo', ['photo' => $this->png(256)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('avatar_url', '/avatars/'.$user->id.'?v=1');
        $this->assertSame(1, $user->fresh()->avatar_version);
        $this->get('/avatars/'.$user->id)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");

        $this->actingAs($other)->get('/avatars/'.$user->id)->assertNotFound();

        $this->actingAs($user)->post('/settings/profile/photo', ['photo' => $this->png(256)], ['Accept' => 'application/json'])
            ->assertJsonPath('avatar_url', '/avatars/'.$user->id.'?v=2');
        $this->deleteJson('/settings/profile/photo')->assertOk()->assertJsonPath('avatar_url', null);
        $this->assertNull($user->fresh()->avatar_version);
        $this->assertDatabaseCount('user_avatars', 0);
        $this->get('/avatars/'.$user->id)->assertNotFound();
    }

    public function test_uncropped_oversized_or_non_image_uploads_are_rejected(): void
    {
        $user = User::factory()->create(['email' => 'reject@webmail.test']);
        $this->actingAs($user);

        $this->post('/settings/profile/photo', ['photo' => $this->png(300)], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->post('/settings/profile/photo', ['photo' => UploadedFile::fake()->createWithContent('photo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/settings/profile/photo', ['photo' => UploadedFile::fake()->create('photo.jpg', 200)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('user_avatars', 0);
        $this->assertNull($user->fresh()->avatar_version);
    }

    public function test_a_signed_in_account_sees_another_avatar_only_while_its_session_entry_is_still_valid(): void
    {
        $owner = User::factory()->create(['email' => 'switch-owner@webmail.test']);
        $viewer = User::factory()->create(['email' => 'switch-viewer@webmail.test']);
        $this->actingAs($owner)->post('/settings/profile/photo', ['photo' => $this->png(256)], ['Accept' => 'application/json'])->assertOk();

        $entry = fn () => [SignedInAccounts::KEY => [$owner->id => ['mfa' => false, 'hash' => $owner->fresh()->getAuthPassword(), 'version' => (int) $owner->fresh()->auth_version]]];
        $this->actingAs($viewer)->withSession($entry())->get('/avatars/'.$owner->id)->assertOk();

        $owner->forceFill(['auth_version' => $owner->auth_version + 1])->save();
        $this->flushSession();
        $this->actingAs($viewer)->withSession([SignedInAccounts::KEY => [$owner->id => ['mfa' => false, 'hash' => $owner->getAuthPassword(), 'version' => 0]]])
            ->get('/avatars/'.$owner->id)->assertNotFound();
    }

    public function test_avatars_follow_the_account_when_it_is_deleted(): void
    {
        $user = User::factory()->create(['email' => 'cascade@webmail.test']);
        $this->actingAs($user)->post('/settings/profile/photo', ['photo' => $this->png(256)], ['Accept' => 'application/json'])->assertOk();
        $user->delete();
        $this->assertSame(0, UserAvatar::count());
    }

    private function png(int $size): UploadedFile
    {
        $rows = '';
        for ($y = 0; $y < $size; $y++) {
            $rows .= "\0".str_repeat("\x3c\x6e\xa8", $size);
        }
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 2, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress($rows))
            .$chunk('IEND', '');

        return UploadedFile::fake()->createWithContent('photo.png', $png);
    }
}
