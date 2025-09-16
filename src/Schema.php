<?php

namespace huaweichenai\gbase;

use huaweichenai\gbase\ColumnSchema;
use yii;
use yii\db\Expression;
use yii\helpers\ArrayHelper;

/**
 * @author wangjian
 * @since 1.0
 */
class Schema extends \yii\db\Schema
{
    public $ignoreFields = [];
    
    /**
     * @var array mapping from physical column types (keys) to abstract column types (values)
     */
    public $typeMap = [
        'decimal' => self::TYPE_DECIMAL,
        'varchar' => self::TYPE_STRING,
        'date' => self::TYPE_DATE,
        'time' => self::TYPE_TIME,
        'timestamp' => self::TYPE_DATETIME,
        'binary' => self::TYPE_BINARY,

    ];
    
    private $_tables = [];
    
    /**
     * Store BaseTableName for each table occurrence ton improve parsing speed
     * @var array 
     */
    private $_tableMap = [];
    
    
     /**
     * Quotes a string value for use in a query.
     * Note that if the parameter is not a string, it will be returned without change.
     * @param string $str string to be quoted
     * @return string the properly quoted string
     * @see http://www.php.net/manual/en/function.PDO-quote.php
     */
    public function quoteValue($str)
    {
        /*if ( $str instanceof \DateTime) {
            return  "'{d " .$str->format('m-d-Y')."}'";
        }*/
        if (!is_string($str)) {
            return $str;
        }
       
        if ( preg_match('/^\d{4}-\d{2}-\d{2}$/', $str))
            return "{d '$str'}";
        if ( preg_match('/^\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}:\d{2}$/', $str))
            return "{ts '$str'}";
        if ( preg_match('/^\d{2}:\d{2}:\d{2}$/', $str))
            return "{t '$str'}";
         if ( preg_match('/^••varchar••(.*)/s', $str, $match))
                $str = $match[1];
        if ( preg_match('/^••decimal••(.*)/', $str, $match))
                return $match[1];
        
        // the driver doesn't support quote (e.g. oci)
        //return "'" . addslashes(str_replace("'", "\'", $str)) . "'";
        return "'" . str_replace("'", "''", $str) . "'";
    }

    /**
     * Quotes a table name for use in a query.
     * A simple table name has no schema prefix.
     * @param string $name table name.
     * @return string the properly quoted table name.
     */
    public function quoteSimpleTableName($name)
    {
        return $name;
    }

    /**
     * Quotes a column name for use in a query.
     * A simple column name has no prefix.
     * @param string $name column name.
     * @return string the properly quoted column name.
     */
    public function quoteSimpleColumnName($name)
    {
        return $name;
    }

    /**
     * Creates a query builder for FileMaker ODBC database.
     * @return QueryBuilder query builder interface.
     */
    public function createQueryBuilder()
    {
        return new QueryBuilder($this->db);
    }

    /**
     * Loads the metadata for the specified table.
     * @param string $name table name
     * @return TableSchema|null driver dependent table metadata. Null if the table does not exist.
     */
    public function loadTableSchema($name)
    {
        $table = new TableSchema();
        $this->resolveTableNames($table, $name);
        if ($this->findColumns($table)) {
            $this->findConstraints($table);
            return $table;
        } else {
            return null;
        }
    }

    /**
     * Resolves the table name and schema name (if any).
     * @param TableSchema $table the table metadata object
     * @param string $name the table name
     */
    protected function resolveTableNames( TableSchema $table, $name)
    {
        $parts = explode('.', str_replace('`', '', $name));
        if (isset($parts[1])) {
            $table->schemaName = $parts[0];
            $table->name = $parts[1];
            $table->fullName = $table->schemaName . '.' . $table->name;
        } else {
            $table->fullName = $table->name = $parts[0];
        }
    }

    /**
     * Loads the column information into a [[ColumnSchema]] object.
     * @param array $info column information
     * @return ColumnSchema the column schema object
     */
    protected function loadColumnSchema($info)
    {
        $column = $this->createColumnSchema();

        $column->name = $info['field'];
        $column->allowNull = (isset($info['null']) && $info['null'] === 'YES');
        $column->isPrimaryKey = isset($info['key']) && strpos($info['key'], 'PRI') !== false;
        $column->autoIncrement = isset($info['extra']) && stripos($info['extra'], 'auto_increment') !== false;
        $column->comment = isset($info['comment']) ? $info['comment'] : '';

        $column->dbType = $info['type'];
        $column->unsigned = stripos($column->dbType, 'unsigned') !== false;

        $column->type = self::TYPE_STRING;
        if (preg_match('/^(\w+)(?:\(([^\)]+)\))?/', $column->dbType, $matches)) {
            $type = strtolower($matches[1]);
            if (isset($this->typeMap[$type])) {
                $column->type = $this->typeMap[$type];
            }
            if (!empty($matches[2])) {
                if ($type === 'enum') {
                    preg_match_all("/'[^']*'/", $matches[2], $values);
                    foreach ($values[0] as $i => $value) {
                        $values[$i] = trim($value, "'");
                    }
                    $column->enumValues = $values;
                } else {
                    $values = explode(',', $matches[2]);
                    $column->size = $column->precision = (int) $values[0];
                    if (isset($values[1])) {
                        $column->scale = (int) $values[1];
                    }
                    if ($column->size === 1 && $type === 'bit') {
                        $column->type = 'boolean';
                    } elseif ($type === 'bit') {
                        if ($column->size > 32) {
                            $column->type = 'bigint';
                        } elseif ($column->size === 32) {
                            $column->type = 'integer';
                        }
                    }
                }
            }
        }

        $column->phpType = $this->getColumnPhpType($column);

        if (!$column->isPrimaryKey) {
            /**
             * When displayed in the INFORMATION_SCHEMA.COLUMNS table, a default CURRENT TIMESTAMP is displayed
             * as CURRENT_TIMESTAMP up until MariaDB 10.2.2, and as current_timestamp() from MariaDB 10.2.3.
             *
             * See details here: https://mariadb.com/kb/en/library/now/#description
             */
            if (in_array($column->type, ['timestamp', 'datetime', 'date', 'time'])
                && isset($info['default'])
                && preg_match('/^current_timestamp(?:\(([0-9]*)\))?$/i', $info['default'], $matches)) {
                $column->defaultValue = new Expression('CURRENT_TIMESTAMP' . (!empty($matches[1]) ? '(' . $matches[1] . ')' : ''));
            } elseif (isset($type) && $type === 'bit') {
                $column->defaultValue = bindec(trim(isset($info['default']) ? $info['default'] : '', 'b\''));
            } else {
                $column->defaultValue = $column->phpTypecast(isset($info['default']) ? $info['default'] : '');
            }
        }

        return $column;
    }

    /**
     * Collects the metadata of table columns.
     * @param TableSchema $table the table metadata
     * @return boolean whether the table exists in the database
     */
    protected function findColumns(TableSchema $table)
    {
        $tableName = $this->quoteTableName($table->fullName);

        $sql="SELECT * FROM systables where tabname='{$tableName}'";

        $tableInfo = $this->db->createCommand($sql)->queryOne();

        $tableId = ArrayHelper::getValue($tableInfo, 'tabid');


        $sql="SELECT colname as Field, coltype as Type, collength as Length FROM syscolumns where tabid={$tableId}";
        $columns = $this->db->createCommand($sql)->queryAll();
        try {
            $columns = $this->db->createCommand($sql)->queryAll();
        } catch (\Exception $e) {
            $previous = $e->getPrevious();
            if ($previous instanceof \PDOException && strpos($previous->getMessage(), 'SQLSTATE[42S02') !== false) {
                // table does not exist
                // https://dev.mysql.com/doc/refman/5.5/en/error-messages-server.html#error_er_bad_table_error
                return false;
            }
            throw $e;
        }
        foreach ($columns as $info) {
            if ($this->db->slavePdo->getAttribute(\PDO::ATTR_CASE) !== \PDO::CASE_LOWER) {
                $info = array_change_key_case($info, CASE_LOWER);
            }
            $column = $this->loadColumnSchema($info);
            $table->columns[$column->name] = $column;
            if ($column->isPrimaryKey) {
                $table->primaryKey[] = $column->name;
                if ($column->autoIncrement) {
                    $table->sequenceName = '';
                }
            }
        }

        return true;
    }

    /**
     * Returns all table names in the database.
     * @param string $schema the schema of the tables. Defaults to empty string, meaning the current or default schema.
     * @return array all table names in the database. The names have NO schema name prefix.
     */
    protected function findTableNames($schema = '')
    {
        $sql = 'SHOW TABLES';
        if ($schema !== '') {
            $sql .= ' FROM ' . $this->quoteSimpleTableName($schema);
        }

        return $this->db->createCommand($sql)->queryColumn();
    }
    
    /**
     * Collects the foreign key column details for the given table.
     * @param TableSchema $table the table metadata
     */
    protected function findConstraints($table)
    {

        return [];
    }
    
     protected function getTableNameFromXXX($XXX) {

         return [];
     }
     
     /**
     * Extracts the PHP type from abstract DB type.
     * @param ColumnSchema $column the column schema information
     * @return string PHP type name
     */
    protected function getColumnPhpType($column)
    {
        static $typeMap = [
            // abstract type => php type
            'smallint' => 'integer',
            'decimal' => 'integer',
            'integer' => 'integer',
            'bigint' => 'integer',
            'boolean' => 'boolean',
            'float' => 'double',
            'binary' => 'resource',
            'date' => 'date',
            'time' => 'time',
            'timestamp' => 'timestamp',
        ];
        if (isset($typeMap[$column->type])) {
            if ($column->type === 'bigint') {
                return PHP_INT_SIZE == 8 && !$column->unsigned ? 'integer' : 'string';
            } elseif ($column->type === 'integer') {
                return PHP_INT_SIZE == 4 && $column->unsigned ? 'string' : 'integer';
            } else {
                return $typeMap[$column->type];
            }
        } else {
            return 'string';
        }
    }
    
    /**
     * @return ColumnSchema
     * @throws \yii\base\InvalidConfigException
     */
    protected function createColumnSchema()
    {
        return Yii::createObject('huaweichenai\gbase\ColumnSchema');
    }

    
    /**
     * Array of columns indexed by fieldName present in specfied table
     * @param string $tableName
     * @return ColumnSchema[]
     */
    public function listFields($tableName){
        return [];
        
    }
    
    /**
     * Returns the ID of the last inserted row or sequence value.
     * @param string $sequenceName name of the sequence object (required by some DBMS)
     * @return string the row ID of the last row inserted, or the last value retrieved from the sequence object
     * @throws InvalidCallException if the DB connection is not active
     * @see http://www.php.net/manual/en/function.PDO-lastInsertId.php
     */
    public function getLastInsertID($sequenceName = '')
    {
        if ( empty($sequenceName) )
                return null;
        
        $tableSchema = $this->getTableSchema($sequenceName);
        if ($this->db->isActive) {
            $id = $this->db->createCommand("SELECT MAX(".$tableSchema->primaryKey[0].") FROM $sequenceName")->queryColumn();
            return $this->db->createCommand("SELECT MAX(".$tableSchema->primaryKey[0].") FROM $sequenceName")->queryColumn()[0];
            
        } else {
            throw new InvalidCallException('DB Connection is not active.');
        }
    }
    
    /**
     * Executes the INSERT command, returning primary key values.
     * @param string $table the table that new rows will be inserted into.
     * @param array $columns the column data (name => value) to be inserted into the table.
     * @return array primary key values or false if the command fails
     * @since 2.0.4
     */
    public function insert($table, $columns)
    {
        $command = $this->db->createCommand()->insert($table, $columns);

        if (!$command->execute()) {
            return false;
        }
        $tableSchema = $this->getTableSchema($table);
        $result = [];
        foreach ($tableSchema->primaryKey as $name) {  
                $result[$name] = $this->getLastInsertID($table);
        }
        return $result;
    }
}
