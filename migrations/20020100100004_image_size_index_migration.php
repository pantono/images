<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class ImageSizeIndexMigration extends AbstractMigration
{
    public function up(): void
    {
        $this->table('image_size')
            ->addIndex(['image_id', 'size_type_id', 'file_id'], ['name' => 'image_size_image_id_size_type_idx'])
            ->update();
    }

    public function down(): void
    {
        $this->table('image_size')
            ->removeIndexByName('image_size_image_id_size_type_idx')
            ->update();
    }
}
