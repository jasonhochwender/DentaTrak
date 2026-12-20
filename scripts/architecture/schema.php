<?php
// Metadata only. Do not export defaults, comments, expressions, credentials or rows.
function architectureSchema(PDO $db, string $environment): array {
    $schema = ['environment'=>$environment,'captured'=>gmdate('c'),'tables'=>[],'relations'=>[]];
    foreach ($db->query("SELECT TABLE_NAME,COLUMN_NAME,DATA_TYPE,IS_NULLABLE,COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM) as [$table,$field,$type,$nullable,$key]) {
        $schema['tables'][$table][] = [$field,$type,$nullable==='YES',$key];
    }
    foreach ($db->query("SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME,CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM) as $link) {
        $schema['relations'][]=$link;
    }
    if (!$schema['tables']) throw new RuntimeException('No readable schema');
    return $schema;
}
