<?php

namespace huaweichenai\gbase;

/**
 * @author wangjian
 * @since 1.0
 */
class QueryBuilder extends \yii\db\QueryBuilder {
    

    /**
     * @var Connection the database connection.
     */
    public $db;
    
    /**
     * Generates a SELECT SQL statement from a [[Query]] object.
     * @param Query $query the [[Query]] object from which the SQL statement will be generated.
     * @param array $params the parameters to be bound to the generated SQL statement. These parameters will
     * be included in the result with the additional parameters generated during the query building process.
     * @return array the generated SQL statement (the first array element) and the corresponding
     * parameters to be bound to the SQL statement (the second array element). The parameters returned
     * include those provided in `$params`.
     */
    public function build($query, $params = [])
    {
        $query = $query->prepare($this);
        
        
        if(empty($query->select)){
            $schema = $this->db->getSchema();
            //$tables = $this->qu
            foreach ( $query->from as $i => $table){
                foreach ( $schema->listFields($table) as $fieldName => $column ){
                    if ( $column['FieldType'] == 'binary'){ //Cast containers as text to retrieve names
                        $query->select[] = "CAST($fieldName AS VARCHAR) as $fieldName";
                    } else {
                        $query->select[] = $fieldName;
                    }
                }
            }
        } 

        $params = empty($params) ? $query->params : array_merge($params, $query->params);

        $clauses = [
            $this->buildSelect($query->select, $params, $query->distinct, $query->selectOption),
            $this->buildFrom($query->from, $params),
            $this->buildJoin($query->join, $params),
            $this->buildWhere($query->where, $params),
            $this->buildGroupBy($query->groupBy),
            $this->buildHaving($query->having, $params),
        ];

        $sql = implode($this->separator, array_filter($clauses));
        $sql = $this->buildOrderByAndLimit($sql, $query->orderBy, $query->limit, $query->offset);

        $union = $this->buildUnion($query->union, $params);
        if ($union !== '') {
            $sql = "($sql){$this->separator}$union";
        }

        return [$sql, $params];
    }
    
    /**
     * Creates an SQL expressions with the `LIKE` operator.
     * @param string $operator the operator to use (e.g. `LIKE`, `NOT LIKE`, `OR LIKE` or `OR NOT LIKE`)
     * @param array $operands an array of two or three operands
     *
     * - The first operand is the column name.
     * - The second operand is a single value or an array of values that column value
     *   should be compared with. If it is an empty array the generated expression will
     *   be a `false` value if operator is `LIKE` or `OR LIKE`, and empty if operator
     *   is `NOT LIKE` or `OR NOT LIKE`.
     * - An optional third operand can also be provided to specify how to escape special characters
     *   in the value(s). The operand should be an array of mappings from the special characters to their
     *   escaped counterparts. If this operand is not provided, a default escape mapping will be used.
     *   You may use `false` or an empty array to indicate the values are already escaped and no escape
     *   should be applied. Note that when using an escape mapping (or the third operand is not provided),
     *   the values will be automatically enclosed within a pair of percentage characters.
     * @param array $params the binding parameters to be populated
     * @return string the generated SQL expression
     * @throws InvalidParamException if wrong number of operands have been given.
     */
    public function buildLikeCondition($operator, $operands, &$params)
    {
        if (!isset($operands[0], $operands[1])) {
            throw new InvalidParamException("Operator '$operator' requires two operands.");
        }

        $escape = isset($operands[2]) ? $operands[2] : ['%' => '\%',
            //'_' => '\_',
            '\\' => '\\\\'];
        unset($operands[2]);

        if (!preg_match('/^(AND |OR |)(((NOT |))I?LIKE)/', $operator, $matches)) {
            throw new InvalidParamException("Invalid operator '$operator'.");
        }
        $andor = ' ' . (!empty($matches[1]) ? $matches[1] : 'AND ');
        $not = !empty($matches[3]);
        $operator = $matches[2];

        list($column, $values) = $operands;

        if (!is_array($values)) {
            $values = [$values];
        }

        if (empty($values)) {
            return $not ? '' : '0=1';
        }

        if (strpos($column, '(') === false) {
            $column = $this->db->quoteColumnName($column);
        }

        $parts = [];
        foreach ($values as $value) {
            if ($value instanceof Expression) {
                foreach ($value->params as $n => $v) {
                    $params[$n] = $v;
                }
                $phName = $value->expression;
            } else {
                $phName = self::PARAM_PREFIX . count($params);
                $params[$phName] = empty($escape) ? $value : ('%' . strtr($value, $escape) . '%');
            }
            $parts[] = "$column $operator $phName";
        }

        return implode($andor, $parts);
    }

    /**
     * Creates a SELECT EXISTS() SQL statement.
     * @param string $rawSql the subquery in a raw form to select from.
     * @return string the SELECT EXISTS() SQL statement.
     * @since 2.0.8
     */
    public function selectExists($rawSql)
    {
        return $rawSql;
    }


    public function createTable($table, $columns, $options = null)
    {
        $cols = [];
        $primaryKey = '';
        foreach ($columns as $name => $type) {
            if (is_string($name)) {
                $columnType = $this->getColumnType($type);
                if ($columnType == 'pk') {
                    $columnType = 'SERIAL not null';
                    $primaryKey = $name;
                }
                $col = $this->db->quoteColumnName($name) . ' ' . $columnType;

                //信息替换
                $col = str_replace(['NOT NULL'], '', $col);

                $col = str_replace('tinyint', 'INTEGER', $col);
                $col = str_replace('smallint', 'INTEGER', $col);
                $col = str_replace('integer', 'INTEGER', $col);
                $col = str_replace('DEFAULT', 'default', $col);
                $col = str_replace('string', 'VARCHAR', $col);
                $col = str_replace('text', 'VARCHAR(5120)', $col);

                $col = preg_replace('/INTEGER\(\d+\)/', 'INTEGER', $col);
                $cols[] = "\t" . $col;
            } else {
                $cols[] = "\t" . $type;
            }

        }

        if ($primaryKey) {
            $cols[] = "\t" . 'primary key ('. $primaryKey .') constraint ' . $primaryKey . $this->db->quoteTableName($table);
        }

        $sql = 'CREATE TABLE ' . $this->db->quoteTableName($table) . " (\n" . implode(",\n", $cols) . "\n)";

        $sql = $sql . ' in datadbs01 extent size 64 next size 64 lock mode row;';

        return $sql;
    }

    public function createIndex($name, $table, $columns, $unique = false)
    {
        return '';
    }

    public function addCommentOnColumn($table, $column, $comment)
    {
        return '';
    }

    public function addColumn($table, $column, $type)
    {

        $sql = 'alter table ' . $this->db->quoteTableName($table)
            . ' add (' . $this->db->quoteColumnName($column) . ' '
            . $this->getColumnType($type) . ')';
        //信息替换
        $sql = str_replace(['NOT NULL'], '', $sql);

        $sql = str_replace('tinyint', 'INTEGER', $sql);
        $sql = str_replace('smallint', 'INTEGER', $sql);
        $sql = str_replace('integer', 'INTEGER', $sql);
        $sql = str_replace('DEFAULT', 'default', $sql);
        $sql = str_replace('string', 'VARCHAR', $sql);
        $sql = str_replace('text', 'VARCHAR(5120)', $sql);

        $sql = preg_replace('/INTEGER\(\d+\)/', 'INTEGER', $sql);

        return $sql;
    }
}
