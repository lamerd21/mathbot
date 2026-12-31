<?php
// Small, uncompressed OOXML package for shared hosts without ext-zip.
// Inline strings preserve leading zeros and never evaluate student input as formulas.
function attendanceXlsx(array $rows): string {
 $xml='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
 $ns='http://schemas.openxmlformats.org/';
 $sheet=$xml.'<worksheet xmlns="'.$ns.'spreadsheetml/2006/main"><sheetViews><sheetView rightToLeft="1" workbookViewId="0"><pane xSplit="2" ySplit="1" topLeftCell="C2" state="frozen"/></sheetView></sheetViews><cols><col min="1" max="16384" width="24" customWidth="1"/></cols><sheetData>';
 foreach($rows as $i=>$line){
  if(count($line)>16384)throw new LengthException('Excel column limit');
  $sheet.='<row r="'.($i+1).'">';
  foreach($line as $value){
   $str=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u','',(string)$value);
   $sheet.='<c t="inlineStr"><is><t>'.htmlspecialchars($str,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</t></is></c>';
  }
  $sheet.='</row>';
 }
 $sheet.='</sheetData></worksheet>';
 $files=[
  '[Content_Types].xml'=>$xml.'<Types xmlns="'.$ns.'package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
  '_rels/.rels'=>$xml.'<Relationships xmlns="'.$ns.'package/2006/relationships"><Relationship Id="rId1" Type="'.$ns.'officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
  'xl/workbook.xml'=>$xml.'<workbook xmlns="'.$ns.'spreadsheetml/2006/main" xmlns:r="'.$ns.'officeDocument/2006/relationships"><sheets><sheet name="حضور و غیاب" sheetId="1" r:id="rId1"/></sheets></workbook>',
  'xl/_rels/workbook.xml.rels'=>$xml.'<Relationships xmlns="'.$ns.'package/2006/relationships"><Relationship Id="rId1" Type="'.$ns.'officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
  'xl/worksheets/sheet1.xml'=>$sheet
 ];
 $body=$directory='';
 foreach($files as $name=>$content){
  $n=strlen($content);
  $header=pack('vvvvvVVVvv',20,0,0,0,33,crc32($content),$n,$n,strlen($name),0);
  $directory.="PK\x01\x02".pack('v',20).$header.pack('vvvVV',0,0,0,0,strlen($body)).$name;
  $body.="PK\x03\x04".$header.$name.$content;
 }
 return $body.$directory."PK\x05\x06".pack('vvvvVVv',0,0,count($files),count($files),strlen($directory),strlen($body),0);
}
