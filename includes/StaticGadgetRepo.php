<?php

namespace MediaWiki\Extension\Gadgets;

/**
 * @internal For use in tests.
 */
class StaticGadgetRepo extends GadgetRepo {

	/**
	 * @param Gadget[] $gadgets
	 */
	public function __construct( private readonly array $gadgets ) {
	}

	public function getGadgetIds(): array {
		return array_keys( $this->gadgets );
	}

	public function getGadgetById( string $id ): ?Gadget {
		return $this->gadgets[$id] ?? null;
	}
}
