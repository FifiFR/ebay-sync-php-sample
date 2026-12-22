<?php

namespace Modules\CreateMyWebsite\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Catégorie eBay fixée à la main pour UN produit d'une boutique : prioritaire sur la correspondance de sa catégorie
 * CMW ({@see WebsiteEbayCategoryMap}) et sur la suggestion d'eBay sur son nom.
 * `aspects` = attributs obligatoires de la catégorie eBay, relus à l'enregistrement (Taxonomy API).
 */
class WebsiteEbayProductCategory extends Model
{
    use \Modules\CreateMyWebsite\Support\Database\UsesModuleTable;

    protected $fillable = ['website_id', 'website_product_id', 'ebay_category_id', 'ebay_category_name', 'aspects'];

    protected function casts(): array
    {
        return ['aspects' => 'array', 'website_product_id' => 'integer'];
    }
}
