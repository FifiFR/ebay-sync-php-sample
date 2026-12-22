<?php

namespace Modules\CreateMyWebsite\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Catégorie CMW vers catégorie eBay d'une boutique, mémorisée et modifiable.
 * `website_product_category_id` = 0 : catégorie eBay par défaut (produit sans catégorie CMW correspondante).
 * `aspects` = attributs obligatoires de la catégorie eBay, relus à l'enregistrement (Taxonomy API).
 */
class WebsiteEbayCategoryMap extends Model
{
    use \Modules\CreateMyWebsite\Support\Database\UsesModuleTable;

    protected $fillable = ['website_id', 'website_product_category_id', 'ebay_category_id', 'ebay_category_name', 'aspects'];

    protected function casts(): array
    {
        return ['aspects' => 'array', 'website_product_category_id' => 'integer'];
    }
}
