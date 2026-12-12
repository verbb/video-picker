<?php
namespace verbb\videopicker\migrations;

use craft\db\Migration;

class m261209_000000_source_cache_mediumtext extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // A source's explorer cache holds every playlist or folder of the account, which can pass the 64 KB of a MySQL
        // `text` column. PostgreSQL's `text` has no such limit, so only MySQL needs the change.
        if ($this->db->getIsMysql()) {
            $this->alterColumn('{{%video_picker_sources}}', 'cache', $this->mediumText());
        }

        return true;
    }
}
