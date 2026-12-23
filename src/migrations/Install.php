<?php
namespace verbb\videopicker\migrations;

use craft\db\Migration;

use verbb\auth\Auth;

class Install extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Ensure that the Auth module kicks off setting up tables
        Auth::getInstance()->migrator->up();

        $this->createTables();
        $this->createIndexes();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTables();

        // Delete all tokens for this plugin
        Auth::getInstance()->getTokens()->deleteTokensByOwner('video-picker');

        return true;
    }

    public function createTables(): void
    {
        $this->archiveTableIfExists('{{%video_picker_sources}}');
        $this->createTable('{{%video_picker_sources}}', [
            'id' => $this->primaryKey(),
            'name' => $this->string()->notNull(),
            'handle' => $this->string()->notNull(),
            'enabled' => $this->boolean(),
            'type' => $this->string()->notNull(),
            'settings' => $this->text(),
            'sortOrder' => $this->smallInteger()->unsigned(),
            'cache' => $this->mediumText(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->archiveTableIfExists('{{%video_picker_videos}}');
        $this->createTable('{{%video_picker_videos}}', [
            'id' => $this->primaryKey(),
            'videoId' => $this->string()->notNull(),
            // Video IDs in URLs are case-sensitive, but MySQL's default collations aren't.
            'videoUrl' => $this->db->getIsMysql() ? 'varchar(255) BINARY NOT NULL' : $this->string()->notNull(),
            'data' => $this->mediumText(),
            'dataVersion' => $this->smallInteger()->notNull()->defaultValue(0),
            'fetchedAt' => $this->dateTime()->null(),
            'expiresAt' => $this->dateTime()->null(),
            'status' => $this->string(32)->notNull()->defaultValue('ok'),
            'lastError' => $this->text()->null(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    public function createIndexes(): void
    {
        $this->createIndex(null, '{{%video_picker_sources}}', ['name'], true);
        $this->createIndex(null, '{{%video_picker_sources}}', ['handle'], true);

        $this->createIndex(null, '{{%video_picker_videos}}', ['videoId'], false);
        $this->createIndex(null, '{{%video_picker_videos}}', ['videoUrl'], true);
        $this->createIndex(null, '{{%video_picker_videos}}', ['expiresAt'], false);
        $this->createIndex(null, '{{%video_picker_videos}}', ['status'], false);
    }

    public function dropTables(): void
    {
        $this->dropTableIfExists('{{%video_picker_sources}}');
        $this->dropTableIfExists('{{%video_picker_videos}}');
    }

}
