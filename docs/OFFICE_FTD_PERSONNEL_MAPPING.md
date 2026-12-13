# FTD medewerkerskoppeling — read-only preview

Contract ftd-person-export/v1 uit FTD #84: broninstantie, exportmoment, exact aantal, ID/generation/naam/archiefstatus. CompanyControl is de personeelsmaster. Dezelfde broninstantie en identiteitskey als de project- en urenketen. Een naam dient uitsluitend als kandidaat, ook bij exact één match. Alleen expliciet geverifieerde koppelingen naar een beschikbare actieve Office-persoon uit een vooraf geautoriseerde personeelslijst kunnen in een actuele inventaris in aanmerking komen voor de actieve afnamescope. Dit is geen recht op een project of verlof-/ureninzage. De preview schrijft niets en geeft geen login, projectteam of OnSite-activering.

De volgende stap moet bestaande project-/personeels-ACL's en bevoegde beheerder gebruiken, private exporthash controleren, geverifieerde één-op-één bronidentiteit en audit duurzaam opslaan, en bestaande actieve medewerkers/teamtoewijzing hercontroleren voordat uren worden gelezen. Geen automatische medewerkercreatie of heractivering, geen live export naar Git. Geen productie.

Contracttests: OfficeFtdPersonImportPreviewTest.php, bestaande centrale bronpoort.
