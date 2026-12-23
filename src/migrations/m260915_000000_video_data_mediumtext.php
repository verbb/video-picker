<?php
namespace verbb\videopicker\migrations;

use craft\db\Migration;

/**
 * This was added after 2.3.0. Its name has an earlier date so that it runs before `m260916` and `m261213`, which read and
 * write the same column. Craft runs every migration that a site hasn't run yet, in name order.
 */
class m260915_000000_video_data_mediumtext extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // PostgreSQL's `text` has no size limit, so only MySQL needs the change.
        if (!$this->db->getIsMysql()) {
            return true;
        }

        $table = '{{%video_picker_videos}}';

        // A snapshot holds the provider's response too, which repeats the description. A long one that isn't in the
        // Latin alphabet can pass the 64 KB of a MySQL `text` column once its characters are escaped.
        $this->alterColumn($table, 'data', $this->mediumText());

        // Without strict mode, MySQL cut those snapshots to fit instead of refusing them, and they can't be read back.
        // `m260916` would stop at one. Without its row, a video is fetched from the provider again.
        $this->delete($table, ['and', ['>=', 'LENGTH([[data]])', 65532], 'JSON_VALID([[data]]) = 0']);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m260915_000000_video_data_mediumtext cannot be reverted.\n";

        return false;
    }
}
