# Gebouwmodel → bestaande glasmodule: conceptgeometrie

## Eigendom en grenzen

- Het native CompanyControl-gebouwmodel is eigenaar van de ruimtelijke conceptpositie en versie. Een glasvak heeft een unieke code binnen het gebouw, een gekoppeld canoniek bouwdeel en bronrevisie, keuze van buitengevel en de lokale rechthoek binnen het bouwdeel. Er wordt geen tweede technisch glasregister aangelegd.
- De bestaande `brebo_glass` module blijft eigenaar van opname, driepuntsmeting, bestelmaat en aftrek, toepassing, catalogusproduct, technisch bewijs, productkeuze en bestaande goedkeuring. De bestaande calculatieoverdracht wijzigt niet.
- Het model herkent niet automatisch welke bouwdelen kozijnen zijn. De beheerder selecteert het bestaande bouwdeel en bevestigt de geometrische vakken. Alleen rechte verticale buitengevels, geen dakbeglazing, interne brandscheidingen, schuine of complexe geometrieën in deze eerste slice.
- Het gemeente-/perceelreferentievlak, afgewerkte vloerpeilen, oriëntatie in geografische coördinaten, toegang aan beide zijden, windparameters, brandscheidingen en productprestatie zijn niet uit het rechthoekige model bewezen. Geen numerieke technische normtoetsing of glasdikteadvies in deze slice. Pas per project de juridisch toepasselijke normversies en onafhankelijk gevalideerde rekenmethoden toe.

## Broncontext

De beheerder kiest glasvak → Glascontext tonen; alleen wanneer de actuele modelinhoud overeenkomt met de geladen opgeslagen revisie. JSON-schema `brebo.building_model.glass_context.v1` bevat `building_id`, `model_revision`, `unit`, omhulling, het gekoppelde bouwdeel (code, ID, revisie, XYZ en maten), het glasvak (code, parent, face, u/v/breedte/hoogte) en opnieuw berekenbare vlakgeometrie. Status is altijd `concept_geometry_only`, `measurement_verified=false`, `engineering_status=requires_expert_review`.

De browsercontext is niet ondertekend, niet autoritatief en kan worden gewijzigd buiten Office. Een bevoegde bronoperator moet de exacte actuele native revisie en expliciete bron-naar-doelkoppeling onafhankelijk teruglezen en controleren. De legacy service `brebo_glass.building_model_context` (`GlassBuildingModelContext::preview`) werkt uitsluitend read-only op een **bestaande** glasschedule-positie. Er is bewust geen nieuwe webroute, cross-databaseverbinding of identiteitsmapping op getalsgelijkheid. De caller moet toegang tot de gekozen legacy en native bron reeds hebben.

De mapping bevat:

- `native_building_id`, `native_model_revision`, `native_element_id`, `native_element_revision`, `native_parent_position`, `pane_code`;
- `legacy_building_nid`, `legacy_project_nid`, `legacy_position_id`;
- `mapping_reference`: verwijzing naar gecontroleerde mappingbeslissing.

De service gebruikt de bestaande glasrepository, vergelijkt alle expliciete identiteiten en dezelfde glasvakcode, valideert de rechthoek binnen het bouwdeel, recomputeert de vlakgeometrie, presenteert conceptmaat en eventueel bestaande geregistreerde bestelmaat afzonderlijk. Ook als de doelpositie eerder technisch is vrijgegeven, geeft deze vergelijking nooit een vrijgavestatus, glasdikte of productvoorstel. Er is geen opslag van mapping of synchronisatie gebouwd. Native Measure, live glasbronhosting, bevoegde mapping en praktijkacceptatie volgen afzonderlijk.

## Engineeringagenda per glasvak

1. Windbelasting: onderbouw geografische gebouwlocatie, terreincategorie, oriëntatie, lokale zone, druk/zuiging, oplegging en toepasselijke normversie.
2. Letselveiligheid: toepassing, afgewerkte vloerpeilen, bereikbare zijden en productclassificatie.
3. Doorvalveiligheid: valhoogte en functie, bevestiging, belasting en restdraagvermogen.
4. Brandoverslag: compartimenten, openingen, overstekken, perceelcontext en bewijs van de complete glas-kozijnconstructie.
5. Glassamenstelling: onafhankelijke keuze binnen-/buitenruit, tussenlagen en productprestatie door bevoegde beoordelaar.

Ieder onderdeel blijft `requires_review`. Er wordt geen product of technisch resultaat verzonnen en de bestaande technische approval-policy, calculatie, inkoop en hoeveelheden worden niet gemuteerd. Nog nodig: integratie van menselijke beoordelingen in de bestaande glasmodule met gevalideerde externe rekenresultaten en normversiebeheer; alleen daarna kan een expliciet technisch vrijgegeven productspecificatie aan hetzelfde glasvak worden gekoppeld.

## Acceptatie

Regressie: twee vakken binnen hetzelfde fictieve bouwdeel, correcte globale XYZ voor vier gevelrichtingen, case-insensitieve unieke codes, overlap en buitenvlakcontroles, behoud ouder concept en canonieke hoeveelheid. Beheerder en read-only, revisieopslag/herladen, geen overdracht van onopgeslagen wijziging, foutieve identiteit, gewijzigde geometrie of opgehoogde vrijgavestatus geweigerd. Eerst bewezen #2739-integratie en Office-test-praktijkacceptatie; vervolgens normale eigen CI/review/integratieslot en fictieve model/glaskoppeling. De legacy bronservice kan alleen echt praktijkgeaccepteerd worden nadat een bevoegde bestaande legacy glasbron en concrete mapping beschikbaar zijn. Geen productie of LiDAR.
