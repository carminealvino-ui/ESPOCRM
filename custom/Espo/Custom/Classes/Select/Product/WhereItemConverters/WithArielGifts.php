<?php
namespace Espo\Custom\Classes\Select\Product\WhereItemConverters;

use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\ItemConverter;
use Espo\Core\Exceptions\BadRequest;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\WhereItem as WhereClauseItem;
use Espo\ORM\Query\SelectBuilder as QueryBuilder;

class WithArielGifts implements ItemConverter
{
    public function convert(QueryBuilder $queryBuilder, Item $item): WhereClauseItem
    {
        $category = $item->getValue();
        if (!is_string($category) || $category === '') throw new BadRequest('Categoria contratto non valida.');
        $categories = QueryBuilder::create()->from('ProductCategoryPath')->select('descendorId')
            ->where(['ascendorId' => $category])->build();
        // Subquery: evita le righe duplicate prodotte dal join sui percorsi delle categorie.
        return Cond::or(
            Cond::in(Expr::column('categoryId'), $categories),
            WhereClause::fromRaw(['brandId' => '69c30625cca809977', 'partNumber*' => 'GDL-OMA-%'])
        );
    }
}
