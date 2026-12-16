<?php
namespace DataWarehouse\Query\Model;

class TableField extends Field
{
    private $_table;
    public function __construct(
        \DataWarehouse\Query\Model\Table $table,
        $fieldname,
        $aliasname = ''
    ) {
        $this->_table = $table;
        parent::__construct($table->getAlias() . '.' . $fieldname, $aliasname==''?$fieldname:$aliasname);
    }

    public function getFieldIdentifier()
    {
        return "{$this->getDefinition()}";
    }
}
