<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ThemePhotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['webmail.provider' => 'mock', 'webmail.domain' => 'webmail.test']);
    }

    public function test_built_in_photo_themes_and_their_controls_are_validated_preferences(): void
    {
        $user = User::factory()->create(['email' => 'theme@webmail.test']);
        $this->actingAs($user)->putJson('/preferences', ['background' => 'lake', 'text_background' => 'dark', 'vignette' => 40, 'blur' => 10])
            ->assertOk()->assertJsonPath('background', 'lake')->assertJsonPath('vignette', 40);
        $this->putJson('/preferences', ['background' => 'beach-house'])->assertUnprocessable();
        $this->putJson('/preferences', ['vignette' => 101])->assertUnprocessable();
        $this->putJson('/preferences', ['transparency' => 70])->assertOk()->assertJsonPath('transparency', 70);
        $this->putJson('/preferences', ['transparency' => 101])->assertUnprocessable();
        $this->putJson('/preferences', ['text_background' => 'grey'])->assertUnprocessable();
        $this->putJson('/preferences', ['background' => 'custom'])->assertUnprocessable()->assertJsonValidationErrors('background');
        $this->actingAs($user->fresh())->get('/settings/themes')->assertOk()->assertSee('data-background="lake"', false)->assertSee('data-text-background="dark"', false);
    }

    public function test_a_custom_photo_becomes_the_theme_and_is_shown_only_to_its_owner(): void
    {
        $user = User::factory()->create(['email' => 'custom@webmail.test']);
        $other = User::factory()->create(['email' => 'custom-other@webmail.test']);

        $this->actingAs($user)->post('/settings/themes/photo', ['photo' => $this->png(640, 400)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('background_url', '/backgrounds/'.$user->id.'?v=1')->assertJsonPath('preferences.background', 'custom');
        $this->get('/backgrounds/'.$user->id)->assertOk()->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $this->actingAs($other)->get('/backgrounds/'.$user->id)->assertNotFound();

        $this->actingAs($user)->deleteJson('/settings/themes/photo')->assertOk()->assertJsonPath('preferences.background', 'none');
        $this->assertNull($user->fresh()->background_version);
        $this->assertDatabaseCount('user_backgrounds', 0);
    }

    public function test_tiny_or_non_image_theme_photos_are_rejected(): void
    {
        $user = User::factory()->create(['email' => 'tiny@webmail.test']);
        $this->actingAs($user)->post('/settings/themes/photo', ['photo' => $this->png(200, 200)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/settings/themes/photo', ['photo' => UploadedFile::fake()->create('theme.jpg', 300)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('user_backgrounds', 0);
    }

    private function png(int $width, int $height): UploadedFile
    {
        $rows = '';
        for ($y = 0; $y < $height; $y++) {
            $rows .= "\0".str_repeat("\x3c\x6e\xa8", $width);
        }
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress($rows))
            .$chunk('IEND', '');

        return UploadedFile::fake()->createWithContent('theme.png', $png);
    }
}
