<?php
namespace verbb\videopicker\migrations;

use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Json;

class m261213_000000_private_video_sources extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $table = '{{%video_picker_videos}}';

        // Fields now trust a private snapshot's source handle, but deleting a source used to leave its handle behind
        // for another account's source to reuse. Without a handle, fields check these videos with the provider again.
        $query = (new Query())
            ->select(['id', 'data'])
            ->from($table)
            ->where(['like', 'data', '"private":true']);

        foreach ($query->batch(100, $this->db) as $rows) {
            foreach ($rows as $row) {
                $data = Json::decodeIfJson($row['data']);

                if (!is_array($data) || !($data['private'] ?? false) || !isset($data['sourceHandle'])) {
                    continue;
                }

                $data['sourceHandle'] = null;

                $this->update($table, ['data' => Json::encode($data, 0)], ['id' => $row['id']], [], false);
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261213_000000_private_video_sources cannot be reverted.\n";

        return false;
    }
}
