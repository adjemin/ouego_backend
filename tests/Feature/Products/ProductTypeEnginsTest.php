<?php

namespace Tests\Feature\Products;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductEnginRelation;
use App\Models\TypeEngin;
use Tests\TestCase;

class ProductTypeEnginsTest extends TestCase
{
    private Customer $customer;

    private Product $gravier;

    private TypeEngin $benne;

    private TypeEngin $plateau;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = Customer::create(['name' => 'Client', 'phone' => '2250700000009', 'is_active' => true]);
        $this->gravier = Product::create(['name' => 'Gravier', 'slug' => 'gravier']);
        $this->benne = TypeEngin::create(['name' => 'Camion benne', 'slug' => 'camion-benne']);
        $this->plateau = TypeEngin::create(['name' => 'Camion plateau', 'slug' => 'camion-plateau']);
    }

    /** @test */
    public function soft_deleted_relations_are_ignored()
    {
        ProductEnginRelation::create(['product_id' => $this->gravier->id, 'type_engin_id' => $this->benne->id])->delete();

        $this->assertCount(0, $this->gravier->typeEngins()->get());
    }

    /**
     * L'API n'a pas de compte administrateur : ces associations, qui décident des chauffeurs invités, se gèrent
     * dans le dashboard.
     *
     * @test
     */
    public function a_customer_cannot_change_the_type_engins_of_a_product()
    {
        $this->gravier->typeEngins()->sync([$this->benne->id]);

        $this->actingAs($this->customer, 'api-customers')
            ->putJson("/api/v1/products/{$this->gravier->id}/type-engins", ['type_engin_ids' => []])
            ->assertNotFound();

        $this->assertSame([$this->benne->id], $this->gravier->typeEngins()->pluck('type_engins.id')->all());
    }

    /** @test */
    public function products_list_exposes_their_type_engins()
    {
        $this->gravier->typeEngins()->sync([$this->benne->id]);

        $this->getJson('/api/v1/products/list')
            ->assertOk()
            ->assertJsonPath('data.0.type_engins.0.slug', 'camion-benne');
    }

    /** @test */
    public function type_engins_list_can_be_filtered_by_product()
    {
        $sable = Product::create(['name' => 'Sable', 'slug' => 'sable']);
        $this->gravier->typeEngins()->sync([$this->benne->id]);
        $sable->typeEngins()->sync([$this->plateau->id]);

        $this->getJson("/api/v1/type-engins/list?product_id={$this->gravier->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->benne->id);

        $this->getJson('/api/v1/type-engins/list')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }
}
