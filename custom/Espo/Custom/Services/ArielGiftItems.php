<?php
namespace Espo\Custom\Services;

use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/** Omaggi con costo catalogo e vendita gratuita. Nessun costo duplicato nel trasporto. */
class ArielGiftItems
{
    public function __construct(private EntityManager $entityManager) {}

    public function isGift(Entity $product): bool
    {
        return str_starts_with((string) $product->get('partNumber'), 'GDL-OMA-');
    }

    public function sync(Entity $quote): void
    {
        if ($quote->getEntityType() !== 'Quote' || $quote->get('productBrandId') !== '69c30625cca809977') return;
        $items = $quote->get('itemList');
        $explicitEnable = $quote->isAttributeChanged('tassoZero') && (bool) $quote->get('tassoZero');
        if (!is_array($items)) {
            $items = [];
            if ($quote->getId()) {
                foreach ($this->entityManager->getRDBRepository('QuoteItem')->where(['quoteId' => $quote->getId()])->order('order')->find() as $item) {
                    $items[] = (object) $item->getValueMap();
                }
            }
        }
        $financing = $this->entityManager->getRDBRepository('Product')->where(['partNumber' => 'GDL-OMA-08'])->findOne();
        $has = false;
        foreach ($items as $index => $item) {
            $item = (object) $item;
            if ($financing && ($item->productId ?? null) === $financing->getId()) {
                if ($quote->isAttributeChanged('tassoZero') && !$quote->get('tassoZero')) {
                    unset($items[$index]);
                    continue;
                }
                $has = true;
                $quote->set('tassoZero', true);
            }
            $items[$index] = $item;
        }
        // La spunta non obbliga a mantenere la riga: una cancellazione resta valida.
        // L'inserimento automatico avviene solo all'attivazione esplicita o sul nuovo contratto.
        if ($quote->get('tassoZero') && !$has && ($explicitEnable || $quote->isNew())) {
            if (!$financing) throw new \RuntimeException('Articolo finanziamento tasso zero non configurato.');
            $items[] = (object) [
                'productId' => $financing->getId(), 'name' => $financing->get('name'),
                'quantity' => 1, 'listPrice' => 0, 'unitPrice' => 0,
                'amount' => 0, 'taxAmount' => 0, 'discount' => 0,
                'taxCodeId' => '69ce7d6fc258d462c', 'order' => count($items) + 1,
                'unitPriceCurrency' => 'EUR', 'listPriceCurrency' => 'EUR',
            ];
            $has = true;
        }
        // Solo i valori storici usati per il tasso zero: gli altri costi manuali restano.
        if (!$quote->isAttributeChanged('shippingCost') && ($has || ($quote->isAttributeChanged('tassoZero') && !$quote->get('tassoZero')))) {
            $shipping = (float) ($quote->get('shippingCost') ?? 0);
            if (abs($shipping - 300) < 0.005 || abs($shipping - 250) < 0.005) $quote->set('shippingCost', 0.0);
        }
        $quote->set('itemList', array_values($items));
    }
}
