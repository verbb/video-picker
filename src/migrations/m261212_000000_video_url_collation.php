<?php
namespace verbb\videopicker\migrations;

use craft\db\Migration;

class m261212_000000_video_url_collation extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Video IDs in URLs are case-sensitive, but MySQL's default collations aren't, so two videos could share a
        // row. PostgreSQL already compares them exactly, so only MySQL needs the change.
        if ($this->db->getIsMysql()) {
            $table = '{{%video_picker_videos}}';
            $column = $this->db->getTableSchema($table, true)->getColumn('videoUrl');

            // Keep the column's character set, which every collation name starts with.
            $charset = explode('_', $column->collation, 2)[0];
            $this->alterColumn($table, 'videoUrl', $this->string()->notNull()->append("COLLATE {$charset}_bin"));
        }

        return true;
    }
}
