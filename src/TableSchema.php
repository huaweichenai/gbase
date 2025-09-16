<?php
namespace huaweichenai\gbase;

/**
 * @author wangjian
 * @since 1.0
 */
class TableSchema extends \yii\db\TableSchema
{
    public $baseTableName;
    
    public function isForeignKey(ColumnSchema $column){
        foreach($this->foreignKeys as $fk){
            if(array_key_exists($column->name, $fk))
                return true;
        }
    }
}
