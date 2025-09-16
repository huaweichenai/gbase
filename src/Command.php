<?php

namespace huaweichenai\gbase;

use yii\helpers\ArrayHelper;

/**
 * prevent use of PDO bindings as it is buggy with FileMaker ODBC connector
 *
 * @author wangjian
 * @since 1.0
 */
class Command extends \yii\db\Command {
   /**
     * Prepares the SQL statement to be executed.
     * For complex SQL statement that is to be executed multiple times,
     * this may improve performance.
     * For SQL statement with binding parameters, this method is invoked
     * automatically.
     * @param boolean $forRead whether this method is called for a read query. If null, it means
     * the SQL statement should be used to determine whether it is for read or write.
     * @throws Exception if there is any DB error
     */
    public function prepare($forRead = null)
    {
        if ($this->pdoStatement) {
            $this->bindPendingParams();
            return;
        }
        $sql = $this->getRawSql();
        $this->params = [];
        if ($this->db->getTransaction()) {
            // master is in a transaction. use the same connection.
            $forRead = false;
        }
        if ($forRead || $forRead === null && $this->db->getSchema()->isReadQuery($sql)) {
            $pdo = $this->db->getSlavePdo();
        } else {
            $pdo = $this->db->getMasterPdo();
        }

        try {
            $this->pdoStatement = $pdo->prepare($sql);
            $this->bindPendingParams();
        } catch (\Exception $e) {
            $message = $e->getMessage() . "\nFailed to prepare SQL: $sql";
            $errorInfo = $e instanceof \PDOException ? $e->errorInfo : null;
            throw new \Exception($message, (int) $e->getCode(), $e);
        }
    }

    public function execute()
    {

        $sql = $this->getSql();
        list($profile, $rawSql) = $this->logQuery(__METHOD__);

        if ($sql == '') {
            return 0;
        }

        $dsn = explode(':', $this->db->dsn);
        $dbh = new \PDO("odbc:" . ArrayHelper::getValue($dsn, 1), $this->db->username, $this->db->password);

        $sth1 = $dbh->prepare($sql);
        if ($this->params) {
            $sth1->execute($this->params);
        } else {
            $sth1->execute();
        }
        return true;
    }
}
