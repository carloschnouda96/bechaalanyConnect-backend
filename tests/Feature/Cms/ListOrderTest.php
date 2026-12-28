<?php

namespace Tests\Feature\Cms;

use App\Category;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsCmsAdmin;
use Tests\TestCase;

/**
 * The Order page posted one input per row, and PHP drops everything past max_input_vars (1000)
 * before the application runs, so a longer list was half saved and still reported success.
 */
class ListOrderTest extends TestCase
{
    use ActsAsCmsAdmin;

    /** @return int[] */
    private function categories(int $count): array
    {
        $last = (int) DB::table('categories')->max('id');
        foreach (array_chunk(range(1, $count), 500) as $chunk) {
            DB::table('categories')->insert(array_map(fn ($i) => ['slug' => 'ord-' . $i . '-' . uniqid(), 'is_active' => 1, 'cms_draft_flag' => 0, 'ht_pos' => $i], $chunk));
        }

        return DB::table('categories')->where('id', '>', $last)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function send(array|string $positions, ?array $rights = null)
    {
        return $this->actingAs($this->cmsAdmin($rights), 'admin')
            ->put($this->cmsUrl('categories/order/positions'), ['positions' => is_array($positions) ? json_encode($positions) : $positions]);
    }

    public function test_the_page_sends_one_field_whatever_the_length(): void
    {
        $ids = $this->categories(3);

        $html = $this->actingAs($this->cmsAdmin(), 'admin')->get($this->cmsUrl('categories/order'))->assertOk()->getContent();

        $this->assertStringNotContainsString('name="ht_pos', $html);
        $this->assertStringContainsString('name="positions"', $html);
        $this->assertStringContainsString('data-id="' . $ids[0] . '"', $html);
        $this->assertStringContainsString($this->cmsUrl('categories/order/positions') . '"', $html);
    }

    public function test_fifteen_hundred_rows_are_all_saved(): void
    {
        $ids = $this->categories(1500);
        $wanted = array_merge([array_pop($ids)], $ids);

        $this->send($wanted)->assertRedirect($this->cmsUrl('categories'))->assertSessionHas('success');

        $this->assertSame($wanted, Category::whereIn('id', $wanted)->orderBy('ht_pos')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(range(1, 1500), Category::whereIn('id', $wanted)->orderBy('ht_pos')->pluck('ht_pos')->map(fn ($p) => (int) $p)->all());
    }

    public function test_a_row_deleted_meanwhile_is_skipped(): void
    {
        [$a, $b, $c] = $this->categories(3);
        DB::table('categories')->where('id', $b)->delete();

        $this->send([$c, $b, $a])->assertSessionHas('success');

        $this->assertSame([$c, $a], Category::whereIn('id', [$a, $c])->orderBy('ht_pos')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_an_unreadable_list_changes_nothing(): void
    {
        [$a, $b] = $this->categories(2);

        foreach (['', '{', '[]', '["x"]', '{"a":1}', "[{$b},{$b}]"] as $bad) {
            $this->send($bad)->assertSessionHasErrors('positions');
        }

        $this->assertSame(1, (int) Category::find($a)->ht_pos);
    }

    public function test_it_needs_the_edit_right_and_a_page_that_can_be_ordered(): void
    {
        $ids = $this->categories(2);

        $this->send($ids, ['categories' => ['browse', 'read', 'add', 'delete']])->assertForbidden();
        $this->send(array_reverse($ids), ['categories' => ['edit']])->assertRedirect();
        $this->actingAs($this->cmsAdmin(), 'admin')->put($this->cmsUrl('users/order/positions'), ['positions' => '[1]'])->assertNotFound();
        $this->actingAs($this->cmsAdmin(), 'admin')->put($this->cmsUrl('nothing/order/positions'), ['positions' => '[1]'])->assertNotFound();
        $this->assertSame('ordered', DB::table('cms_logs')->orderByDesc('id')->value('action'));
    }
}
