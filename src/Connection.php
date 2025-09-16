<?php

namespace huaweichenai\gbase;

/**
 * @author wangjian
 * @since 1.0
 */


class Connection extends \yii\db\Connection
{

    public $pdoClass = 'huaweichenai\gbase\PDO';

     public $schemaMap = [
        'gbase' => [
            'class' => 'huaweichenai\gbase\Schema',
            ]// FileMaker ODBC
       
    ];
     
     /**
     * Creates a command for execution.
     * @param string $sql the SQL statement to be executed
     * @param array $params the parameters to be bound to the SQL statement
     * @return Command the DB command
     */
    public function createCommand($sql = null, $params = [])
    {
        $command = new Command([
            'db' => $this,
            'sql' => $sql,
        ]);

        return $command->bindValues($params);
    }
}
