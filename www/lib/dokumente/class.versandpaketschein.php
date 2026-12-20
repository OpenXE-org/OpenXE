<?php
/*
 * SPDX-FileCopyrightText: 2024 OpenXE-org
 * SPDX-FileCopyrightText: 2019 Xentral (c) Xentral ERP Software GmbH, Fuggerstrasse 11, D-86150 Augsburg, Germany
 *
 * SPDX-License-Identifier: LicenseRef-EGPL-3.1
 */
?>
<?php
if(!class_exists('BriefpapierCustom'))
{
  class BriefpapierCustom extends Briefpapier
  {
    
  }
}

class VersandpaketscheinPDF extends BriefpapierCustom {
  public $doctype;

  function __construct($app,$projekt="", $styleData=null)
  {
    $this->app=$app;
    //parent::Briefpapier();
    $this->doctype="versandpaketschein";
    $this->doctypeOrig="Versandpaket";
    parent::__construct($this->app,$projekt,$styleData);
  }

  function GetVersandpaketschein($id,$info="",$extrafreitext="")
  {
    $this->doctypeid = $id;
    $this->id = $id;
    $this->table = 'versandpakete'; // Alles doppelt und dreifach... $#%#!
    $this->parameter = $info;
    $this->nichtsichtbar_summe = true;
  
    $briefpapier_bearbeiter_ausblenden = $this->app->erp->Firmendaten('briefpapier_bearbeiter_ausblenden');
    $briefpapier_vertrieb_ausblenden = $this->app->erp->Firmendaten('briefpapier_vertrieb_ausblenden');
    $lvl = null;

    $sql = "SELECT DISTINCT
                        lieferschein
                    FROM
                        versandpaket_lieferschein_position vlp
                    INNER JOIN lieferschein_position lp ON
                        vlp.lieferschein_position = lp.id
                    WHERE vlp.versandpaket = ".$id."
                    ORDER BY vlp.id ASC
                    LIMIT 1                    
    ";
    $lieferschein = $this->app->DB->Select($sql);

    $lieferscheindata = $this->app->DB->SelectRow("SELECT sprache, adresse FROM lieferschein WHERE id='$lieferschein' LIMIT 1");
    $sprache = $lieferscheindata['sprache'];
    $adresse = $lieferscheindata['adresse'];
    if(empty($sprache)) {
      $sprache = $this->app->DB->Select("SELECT sprache FROM adresse WHERE id='$adresse' LIMIT 1");
    }
    $this->app->erp->BeschriftungSprache($sprache);

    $this->setRecipientLieferadresse($lieferschein,"lieferschein");

    $sql = "
        SELECT
            vp.datum,
            vp.id versandpaketnummer,
            vp.gewicht,
            vp.tracking,
            vp.tracking_link,
            vp.versandart
        FROM
            versandpakete vp
        WHERE vp.id = ".$id."
    ";

    $data = $this->app->DB->SelectRow($sql);

    $this->zusatzfooter = " (PS$id)";

    $this->doctypeOrig = $this->app->erp->Beschriftung("dokument_versandpaketschein") . " $id";

    $body = $this->app->erp->Beschriftung("Versandpaketschein_header");
    $body = $this->app->erp->ParseUserVars("Versandpaketschein",$id,$body);

    if($this->app->erp->Firmendaten("footer_reihenfolge_Versandpaketschein_aktivieren")=="1")      {
      $footervorlage = $this->app->erp->Firmendaten("footer_reihenfolge_Versandpaketschein");
      if($footervorlage=='') {
        $footervorlage = "{FOOTERVERSANDINFO}{FOOTERFREITEXT}{FOOTEREXTRAFREITEXT}\r\n{FOOTERTEXTVORLAGEVersandpaketschein}";
      }
      $footervorlage = str_replace('{FOOTEREXTRAFREITEXT}',$extrafreitext,$footervorlage);
      $footervorlage = str_replace('{FOOTERTEXTVORLAGEVersandpaketschein}',$this->app->erp->Beschriftung("Versandpaketschein_footer"),$footervorlage);
      $footervorlage  = $this->app->erp->ParseUserVars("Versandpaketschein",$id,$footervorlage);
      $footer = $footervorlage;
    }
    else {
      $footer = $versandinfo."$freitext\r\n$extrafreitext\r\n".$this->app->erp->ParseUserVars("Versandpaketschein",$id,$this->app->erp->Beschriftung("Versandpaketschein_footer"));
    }
   
    $artikel = $this->app->DB->SelectArr("
         SELECT
            l.auftrag,
            auf.ihrebestellnummer,
            vp.id,
            lp.nummer,
            lp.bezeichnung bezeichnung,
            a.hersteller,
            a.herstellernummer,
            TRIM(vlp.menge)+0 menge,
            TRIM(lp.menge)+0 lieferscheinmenge,
            a.gewicht,
            lp.artikelnummerkunde,            
            '' as datum
        FROM
            versandpakete vp
        INNER JOIN
            versandpaket_lieferschein_position vlp ON vlp.versandpaket = vp.id
        INNER JOIN
            lieferschein_position lp ON vlp.lieferschein_position = lp.id
        INNER JOIN
            lieferschein l ON lp.lieferschein = l.id
        INNER JOIN
            artikel a ON lp.artikel = a.id
        LEFT JOIN
            auftrag auf ON l.auftragid = auf.id
        WHERE vp.id = ".$id
    );

    foreach($artikel as $key=>$value) {
        $value['menge'] = ($value['menge'] != $value['lieferscheinmenge'])?($value['menge']." / ".$value['lieferscheinmenge']):$value['menge'];
        $value['beschreibung'] = ltrim($value['beschreibung']).(strpos($value['beschreibung'], str_replace(' ', '', $value['lagertext'])) !== false?'':($value['beschreibung']!=""?"\r\n":'').$value['lagertext']);
        $this->addItem($value);
    }
    
    $this->filename = $data['datum']."_PS".$id.".pdf";
    $this->setBarcode($id);

    $corrDetails = array();

    $corrDetails[$this->app->erp->Beschriftung("dokument_paketnummer")] = $data['versandpaketnummer'];

    if (!empty($data['gewicht'])) {
        $corrDetails[$this->app->erp->Beschriftung("dokument_gewicht")] = $data['gewicht'];
    }
    if (!empty($data['versandart'])) {
        $corrDetails[$this->app->erp->Beschriftung("dokument_versandart")] = $data['versandart'];
    }
    if (!empty($data['tracking'])) {
        $corrDetails[$this->app->erp->Beschriftung("dokument_tracking")] = $data['tracking'];
    }       

    $this->setCorrDetails($corrDetails, true);
  }
}
