<?php

namespace WPStaging\Framework\Database\QueryBuilder;

use WPStaging\Framework\Facades\Escape;





class InsertValues
{
 
    const ROW_VALUES_CONNECTION_CHARSET = 'utf8mb4';






    public function readColumnTypes($db, $tableName)
    {
        $columnTypes = [];
        foreach ($db->get_results("SHOW COLUMNS FROM `{$tableName}`", ARRAY_A) as $column) {
            $columnTypes[strtolower($column['Field'])] = strtolower($column['Type']);
        }

        return $columnTypes;
    }






    public function formatRow($row, $columnTypes)
    {
        $values = [];
        foreach ($row as $column => $value) {
            $values[] = $this->formatValue($value, $columnTypes[strtolower($column)] ?? '');
        }

        return implode(', ', $values);
    }









    public function rowValuesConnectionCharset($db, $tableName, $otherDb = null)
    {
        if (!$this->isMysqlConnection($db) || !$this->isMysqlConnection($otherDb)) {
            return null;
        }

        $connectionCharset = mysqli_character_set_name($db->dbh);
        if (
            $connectionCharset !== mysqli_character_set_name($otherDb->dbh)
            || $connectionCharset === self::ROW_VALUES_CONNECTION_CHARSET
            || $this->tableTextColumnsAllShareTheCharset($db, $tableName, $connectionCharset)
        ) {
            return null;
        }

        return self::ROW_VALUES_CONNECTION_CHARSET;
    }

 
    public function applyRowValuesConnectionCharset($db, $rowValuesCharset)
    {
        if ($rowValuesCharset === null || !$this->isMysqlConnection($db)) {
            return null;
        }

        $previousCharset = mysqli_character_set_name($db->dbh);
        $db->set_charset($db->dbh, $rowValuesCharset);

        return $previousCharset;
    }

 
    public function restoreConnectionCharset($db, $previousCharset)
    {
        if (!$this->isMysqlConnection($db) || $previousCharset === null) {
            return;
        }

        $db->set_charset($db->dbh, $previousCharset);
    }






    private function formatValue($value, $columnType)
    {
        if (is_null($value)) {
            return 'NULL';
        }

        if ($this->columnTypeNeedsHexLiteral($columnType)) {
            return "UNHEX('" . bin2hex($value) . "')";
        }

        return "'" . Escape::mysqlRealEscapeString($value) . "'";
    }






    private function columnTypeNeedsHexLiteral($columnType)
    {
        return preg_match('/binary|blob|^(geometry|geomcollection|geometrycollection|(multi)?(point|linestring|polygon))$/', $columnType) === 1;
    }





    private function isMysqlConnection($db)
    {
        return $db instanceof \wpdb && $db->ready && $db->dbh instanceof \mysqli;
    }









    private function tableTextColumnsAllShareTheCharset($db, $tableName, $connectionCharset)
    {
        foreach ($db->get_col('SHOW COLUMNS FROM `' . $tableName . '`') as $columnName) {
            $columnCharset = $db->get_col_charset($tableName, $columnName);
            if ($columnCharset !== false && !$columnCharset instanceof \WP_Error && $columnCharset !== $connectionCharset) {
                return false;
            }
        }

        return true;
    }
}
