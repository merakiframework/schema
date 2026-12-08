<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Address;

use Meraki\Schema\Field;

/**
 * What an address field checks, by the code a verdict is reported under.
 *
 * @see Field\Check for why a check is an enum rather than a string
 */
enum Check: string implements Field\Check
{
	case CountryRequired = 'countryRequired';
	case AllowedCountries = 'allowedCountries';
	case StreetRequired = 'streetRequired';
	case StreetLineLimit = 'streetLineLimit';
	case StreetVisitable = 'streetVisitable';
	case DependentLocalityRequired = 'dependentLocalityRequired';
	case LocalityRequired = 'localityRequired';
	case SubdivisionRequired = 'subdivisionRequired';
	case KnownSubdivision = 'knownSubdivision';
	case PostalCodeRequired = 'postalCodeRequired';
	case PostalCodeFormat = 'postalCodeFormat';

	public function part(): Part
	{
		return match ($this) {
			self::CountryRequired, self::AllowedCountries => Part::Country,
			self::StreetRequired, self::StreetLineLimit, self::StreetVisitable => Part::Street,
			self::DependentLocalityRequired => Part::DependentLocality,
			self::LocalityRequired => Part::Locality,
			self::SubdivisionRequired, self::KnownSubdivision => Part::Subdivision,
			self::PostalCodeRequired, self::PostalCodeFormat => Part::PostalCode,
		};
	}
}
