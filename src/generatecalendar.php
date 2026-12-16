<?php
require __DIR__.'/vendor/autoload.php';
require __DIR__.'/common.php';
require __DIR__.'/markdown.php';

use \CTApi\CTConfig;
use \CTApi\Models\Calendars\Calendar\CalendarRequest;
use \CTApi\Models\Calendars\Resource\ResourceRequest;
use \CTApi\Models\Events\Service\ServiceRequest;
use \CTApi\Models\Calendars\Appointment\AppointmentRequest;
use \CTApi\Models\Common\Tag\TagRequest;
use \CTApi\Utils\CTDateTimeService;
use \PhpOffice\PhpSpreadsheet\Spreadsheet;
use \PhpOffice\PhpSpreadsheet\Writer\Xlsx;


$printLegende = true;
$excelTitleFontSize= 20;        // Font size of title line
$excelHeaderBGColor= 'dddddd';  // Background color of header line
$excelHeaderFontSize= 12;       // Font size of header line
$excelEvenBGColor= 'eeeeee';    // Background color of even month lines (Only with more than one month)
$excelDateColWidth= 15;
$excelInfoColWidth= 60;          // Width of the "Weitere infos" column (description, wrapped)
$maxRangeMonths= 24;            // Maximum number of months for a user defined date range
$paperFormats= ['A5', 'A4', 'A3', 'A2'];

$buildPDF= true;
$buildXLSX= true;
if (isset($_REQUEST['outputFormatXLSX']))
{
    $buildPDF= false;
    $buildXLSX= true;
}


function cellColor($sheet,$cells,$color){
    $sheet->getStyle($cells)
    ->getFill()
    ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
    ->getStartColor()
    ->setRGB($color); //i.e,colorcode=D3D3D3;
}

ctStartSession();

try
{
    ctCheckCsrf();
    // Reuses the ChurchTools session of the login, the password is not stored
    ctRestoreApiSession();
    // Release the session lock, the export can take a while
    session_write_close();

    //
    // All calendars
    // 
    $visibleCalendars = CalendarRequest::all();
    $outputCalendars= array();
    $outputCalendarsIDS= array();
    foreach ($visibleCalendars as $calendar) {
        if (isset($_POST['CAL_'.$calendar->getId()]))
        {
            array_push($outputCalendars, $calendar);
            array_push($outputCalendarsIDS, $calendar->getId());
        }
    }

    // Collect selected tag IDs
    $selectedTagIds = array();
    $allTags = TagRequest::allAppointmentTags();
    foreach ($allTags as $tag) {
        if (isset($_POST['TAG_'.$tag->getId()])) {
            array_push($selectedTagIds, $tag->getId());
        }
    }

    $showPrivate= false;
    $showPublic= true;
    $requiredValue= $_POST["show_private"];
    if ($requiredValue == "all") {
        $showPrivate= true;
        $showPublic= true;
    } else if ($requiredValue == "private") {
        $showPrivate= true;
        $showPublic= false;
    } else {
        $showPrivate= false;
        $showPublic= true;
    }
    
    if (sizeof($outputCalendars) != 0 )
    {
        $paperFormat = "A4";
        if (isset($_POST['sel_paper']))
        {
            $paperFormat= in_array($_POST['sel_paper'], $paperFormats, true) ? $_POST['sel_paper'] : 'A4';
        }

        $landscape= true;
        if (isset($_POST['orientation']))
        {
            $landscape= $_POST['orientation'] == 'L';
        }

        $printEND= isset($_POST['PrintEND']);
        $useColors= isset($_POST['useColors']);
        $showTags= isset($_POST['showTags']);
        $now = new DateTime();
        $now->setTime(0, 0);

        // Requested period: all months from $firstMonth to $lastMonth (both first of month).
        // $rangeStart/$rangeEnd are only set for a user defined range and clip the
        // first and last month to the selected days.
        $firstMonth= new DateTime('first day of this month');
        $firstMonth->setTime(0, 0);
        $rangeStart= null;
        $rangeEnd= null;
        $selMonth= $_POST['sel_month'] ?? 'now';
        switch ($selMonth)
        {
            case 'prev':
                $firstMonth->modify('-1 month');
                $lastMonth= clone $firstMonth;
                $fileSuffix= $firstMonth->format('Y-m');
                break;
            case 'next':
                $firstMonth->modify('+1 month');
                $lastMonth= clone $firstMonth;
                $fileSuffix= $firstMonth->format('Y-m');
                break;
            case 'prev_year':
            case 'current_year':
            case 'next_year':
                $yearOffset= ['prev_year' => -1, 'current_year' => 0, 'next_year' => 1][$selMonth];
                $firstMonth->setDate(intval($now->format('Y')) + $yearOffset, 1, 1);
                $lastMonth= clone $firstMonth;
                $lastMonth->setDate(intval($firstMonth->format('Y')), 12, 1);
                $fileSuffix= $firstMonth->format('Y');
                break;
            case 'range':
                $rangeStart= DateTime::createFromFormat('!Y-m-d', $_POST['range_from'] ?? '');
                $rangeEnd= DateTime::createFromFormat('!Y-m-d', $_POST['range_to'] ?? '');
                if ($rangeStart === false || $rangeEnd === false)
                {
                    throw new UserInputException('Bitte ein gültiges Von- und Bis-Datum angeben.');
                }
                if ($rangeEnd < $rangeStart)
                {
                    throw new UserInputException('Das Bis-Datum liegt vor dem Von-Datum.');
                }
                $firstMonth= DateTime::createFromFormat('!Y-m-d', $rangeStart->format('Y-m-01'));
                $lastMonth= DateTime::createFromFormat('!Y-m-d', $rangeEnd->format('Y-m-01'));
                $monthCount= $firstMonth->diff($lastMonth)->y * 12 + $firstMonth->diff($lastMonth)->m + 1;
                if ($monthCount > $maxRangeMonths)
                {
                    throw new UserInputException('Der Zeitraum darf höchstens '.$maxRangeMonths.' Monate umfassen.');
                }
                $fileSuffix= $rangeStart->format('Y-m-d').'_'.$rangeEnd->format('Y-m-d');
                break;
            default: // 'now'
                $lastMonth= clone $firstMonth;
                $fileSuffix= $firstMonth->format('Y-m');
                break;
        }
        $multiMonth= $firstMonth != $lastMonth;

        $cal= null;
        $sheet= null;
        $rowPos= 1;
        for ($requestedMonth= clone $firstMonth; $requestedMonth <= $lastMonth; $requestedMonth->modify('+1 month'))
        {
            // Calculate start/end dates of requested month, clipped to a user defined range
            $startDate= clone $requestedMonth;
            $endDate= clone $requestedMonth;
            $endDate->modify('last day of this month');
            if ($rangeStart !== null && $startDate < $rangeStart)
            {
                $startDate= clone $rangeStart;
            }
            if ($rangeEnd !== null && $endDate > $rangeEnd)
            {
                $endDate= clone $rangeEnd;
            }
            $startDate->setTime(0, 0);
            $endDate->setTime(23, 59, 59);

            $dDiffToStart = $startDate->diff($now);
            $dDiffToEnd = $endDate->diff($now);

            $a1= $dDiffToStart->format('%a');
            $a2= $dDiffToEnd->format('%a');

            $numberPreviousDays = (intval($dDiffToStart->format('%a'))+1)*-1;
            $numberNextDays     = intval($dDiffToEnd->format('%a'))+1;

//            echo "Prev: ".$numberPreviousDays . "<br>";
//            echo "Next: ".$numberNextDays . "<br>";
            
            $calEntries= null;
            $resEntries= null;
            if (sizeof($outputCalendars) > 0)
            {
                // Get calendar entries for month
                // Make sure to have a valid expression, and not something like "now - -1"
//                 if ($numberPreviousDays < 0) {
//                     $fromDate= Date('Y-m-d', strtotime('+'.($numberPreviousDays*-1).' days'));
//                 } else {
//                     $fromDate= Date('Y-m-d', strtotime('-'.$numberPreviousDays.' days'));
//                 }
//                 // Make sure to have a valid expression, and not something like "now - -1"
//                 if ($numberNextDays < 0) {
//                     $toDate= Date('Y-m-d', strtotime('-'.($numberNextDays*-1).' days'));
//                 } else {
//                     $toDate= Date('Y-m-d', strtotime('+'.$numberNextDays.' days'));
//                 }

//            var_dump($startDate);
//            var_dump($endDate);
//            
                $fromDate= $startDate->format("Y-m-d");
                $toDate= $endDate->format("Y-m-d");
//            echo "From: ".$fromDate;
//            echo "To  : ".$toDate."<br>";
            
                 
                $calEntries= AppointmentRequest::forCalendars($outputCalendarsIDS)->where('from', $fromDate)
                    ->where('to', $toDate)
                    ->includeTags()
                    ->get();

                $calEntries= filterPublicPrivate($calEntries, $showPublic, $showPrivate);
                $calEntries= filterByTags($calEntries, $selectedTagIds);
//                $calEntriesUnfiltered = $api->getCalendarEvents($outputCalendars, $numberPreviousDays,
//                    $numberNextDays);

                // Filter out entries which are out of date (Due to repeat logic)
                //
                //
//                $calUnsortedEntries= CalendarTools::filterCalendarEntries($calEntriesUnfiltered , $startDate->getTimestamp(), $endDate->getTimestamp());

                // Sort array
//                $calEntries= CalendarTools::sortCalendarEntries($calUnsortedEntries);
            }
//            if (sizeof($outputResources) > 0)
//            {
//                // Get calendar entries for month
//                // $resEntriesUnfiltered
//                $resUnfilteredEntries= $api->getResourceBookings();
//
//                // Filter out entries which are out of date (Due to repeat logic)
//                $resUnsortedEntries= BookingTools::filterBookingEntries($resUnfilteredEntries , $startDate->getTimestamp(), $endDate->getTimestamp());
//
//                // Sort array
//                $resEntries= BookingTools::sortBookingEntries($resUnsortedEntries);
//            }

            if (count($outputCalendars) == 1) {
                $thisCal      = $outputCalendars[0];
                $caption      = $thisCal->getName();
                $printLegende = false;
            } else {
                $caption      = "Kalender";
                $printLegende = true;
            }
            if ($cal == null)
            {
                if ($buildPDF)
                {
                    $cal = new aschild\PDFCalendarBuilder\CalendarBuilder(intval($requestedMonth->format("m")), intval($requestedMonth->format("Y")),
                        $caption, $landscape, 'mm', $paperFormat);
                    /* Customizations */
                    $cal->setDayNames(array('Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag',
                        'Freitag', 'Samstag'));
                    $cal->setMonthNames(array('Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli',
                        'August', 'September', 'Oktober', 'November', 'Dezember'));
                    $cal->setWeekStarts(1); // Europa
                    // $cal->setNumberFontSize(25); Für A3
                    //$cal->setMargins(5,5,5,5);
                    $cal->setResizeRowHeightsIfNeeded(true);
                    $cal->setShrinkFontSizeIfNeeded(true);
                    $cal->setMargins(5,5,5,5);
                    $cal->setPrintEndTime($printEND);
                    $cal->startPDF();
                }
                else
                {
                    // Make XLSX
                    $cal = new Spreadsheet();
                    $sheet = $cal->getActiveSheet();
                    if ($paperFormat == 'A5')
                    {
                        $sheet->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A5);
                    }
                    else if ($paperFormat == 'A4')
                    {
                        $sheet->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4);
                    }
                    else if ($paperFormat == 'A3')
                    {
                        $sheet->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A3);
                    }
                    else if ($paperFormat == 'A2')
                    {
                        $sheet->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A2_PAPER);
                    }
                    else
                    {
                        $sheet->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4);
                    }
                    if ($landscape)
                    {
                        $sheet->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE);
                        $sheet->getPageMargins()->setTop(0.25);
                        $sheet->getPageMargins()->setRight(0.5);
                        $sheet->getPageMargins()->setLeft(0.5);
                        $sheet->getPageMargins()->setBottom(0.25);       
                    }
                    else
                    {
                        $sheet->getPageMargins()->setTop(0.5);
                        $sheet->getPageMargins()->setRight(0.25);
                        $sheet->getPageMargins()->setLeft(0.25);
                        $sheet->getPageMargins()->setBottom(0.5);       
                    }
                    //$sheet->getPageSetup()->setFitToWidth(1);  // Scale to 1 page width
                    //$sheet->getPageSetup()->setFitToHeight(0); // Don't scale to height
                    $sheet->getStyle( 'A'.$rowPos )->getFont()->setBold( true )->setSize($excelTitleFontSize);
                    ctSetText($sheet, 'A'.$rowPos++, $caption);
                    $myCol= 'A';
                    if ($printLegende)
                    {
                        $sheet->getStyle( $myCol.$rowPos )->getFont()->setBold( true )->setSize($excelHeaderFontSize);
                        $sheet->getColumnDimension($myCol)->setAutoSize(true);
                        cellColor($sheet, $myCol.$rowPos, $excelHeaderBGColor);
                        $sheet->setCellValue($myCol.$rowPos, 'Kalender');
                        $myCol++;
                    }
                    $sheet->getStyle( $myCol.$rowPos )->getFont()->setBold( true )->setSize($excelHeaderFontSize);
                    $sheet->getColumnDimension($myCol)->setWidth($excelDateColWidth);
                    cellColor($sheet, $myCol.$rowPos, $excelHeaderBGColor);
                    $sheet->setCellValue($myCol++.$rowPos, 'Start');
                    if ($printEND)
                    {
                        $sheet->getStyle( $myCol.$rowPos )->getFont()->setBold( true )->setSize($excelHeaderFontSize);
                        $sheet->getColumnDimension($myCol)->setWidth($excelDateColWidth);
                        cellColor($sheet, $myCol.$rowPos, $excelHeaderBGColor);
                        $sheet->setCellValue($myCol++.$rowPos, 'Ende');
                    }
                    $sheet->getStyle( $myCol.$rowPos )->getFont()->setBold( true )->setSize($excelHeaderFontSize);
                    $sheet->getColumnDimension($myCol)->setAutoSize(true);
                    cellColor($sheet, $myCol.$rowPos, $excelHeaderBGColor);
                    $sheet->setCellValue($myCol++.$rowPos, 'Titel');
                    $sheet->getStyle( $myCol.$rowPos )->getFont()->setBold( true )->setSize($excelHeaderFontSize);
                    //$sheet->getColumnDimension($myCol)->setAutoSize(true);
                    cellColor($sheet, $myCol.$rowPos, $excelHeaderBGColor);
                    $sheet->setCellValue($myCol++.$rowPos, 'Bemerkung');
                    $sheet->getStyle( $myCol.$rowPos )->getFont()->setBold( true )->setSize($excelHeaderFontSize);
                    $sheet->getColumnDimension($myCol)->setWidth($excelInfoColWidth);
                    cellColor($sheet, $myCol.$rowPos, $excelHeaderBGColor);
                    $sheet->setCellValue($myCol++.$rowPos, 'Weitere infos');
                    $sheet->getStyle( $myCol.$rowPos )->getFont()->setBold( true )->setSize($excelHeaderFontSize);
                    $sheet->getColumnDimension($myCol)->setAutoSize(true);
                    cellColor($sheet, $myCol.$rowPos, $excelHeaderBGColor);
                    $sheet->setCellValue($myCol++.$rowPos, 'Link');
                    $sheet->getStyle( $myCol.$rowPos )->getFont()->setBold( true )->setSize($excelHeaderFontSize);
                    $sheet->getColumnDimension($myCol)->setAutoSize(true);
                    cellColor($sheet, $myCol.$rowPos, $excelHeaderBGColor);
                    $sheet->setCellValue($myCol++.$rowPos, 'Adresse');
                    $sheet->getStyle( $myCol.$rowPos )->getFont()->setBold( true )->setSize($excelHeaderFontSize);
                    $sheet->getColumnDimension($myCol)->setAutoSize(true);
                    cellColor($sheet, $myCol.$rowPos, $excelHeaderBGColor);
                    $sheet->setCellValue($myCol++.$rowPos, 'Tags');
                    $sheet->getStyle( $myCol.$rowPos )->getFont()->setBold( true )->setSize($excelHeaderFontSize);
                    $sheet->getColumnDimension($myCol)->setAutoSize(true);
                    cellColor($sheet, $myCol.$rowPos, $excelHeaderBGColor);
                    $sheet->setCellValue($myCol++.$rowPos, 'Bild');
                    $rowPos++;
                }
            }
            else
            {
                if ($buildPDF)
                {
                    $cal->addMonth(intval($requestedMonth->format("m")), intval($requestedMonth->format("Y")), $caption);
                }
            }

            if ($printLegende && $buildPDF) {
                if (sizeof($outputCalendars) > 0)
                {
                    foreach ($outputCalendars as $thisCal) {
                        if ($useColors) {
                            $cal->addCategory($thisCal->getId(), $thisCal->getName(), getContrastColor($thisCal->getColor()),
                                $thisCal->getColor());
                        } else {
                            $cal->addCategory($thisCal->getId(), $thisCal->getName(), '#ffffff',
                                '#000000');
                        }
                    }
                    $cal->printCategories();
                }
            }

            if ($calEntries != null)
            {
                $tz= new DateTimeZone('Europe/Zurich');
                foreach ($calEntries as $entry) {
                    $calendar  = $entry->getCalendar();
                    $startDate = new DateTime($entry->getStartDate());
                    $startDate->setTimezone($tz);
                    $endDate = new DateTime($entry->getEndDate());
                    $endDate->setTimezone($tz);
                    $title     = $entry->getCaption();
                    $remarks   = $entry->getNote();
                    $moreInfos   = $entry->getInformation();
                    $link   = $entry->getLink();
                    $address = $entry->getAddress();
                    $image  = ($entry->getImage() != null) ? $entry->getImage()->getFileUrl() : "";
                    if ($buildPDF)
                    {
                        if ($remarks != null && strlen(trim($remarks)) > 0) {
                            $title = $title.' ('.$remarks.')';
                        }
                        if ($showTags) {
                            $tagNames= formatTagNames($entry);
                            if (strlen($tagNames) > 0) {
                                $title = $title.' ['.$tagNames.']';
                            }
                        }
                        if ($useColors) {
                            $cal->addEntry($startDate, $endDate, $title, getContrastColor($calendar->getColor()),
                                $calendar->getColor());
                        } else {
                            $cal->addEntry($startDate, $endDate, $title, '#000000',
                                '#ffffff');
                        }
                    }
                    else
                    {
                        $myCol= 'A';
                        if ($printLegende)
                        {
                            ctSetText($sheet, $myCol.$rowPos, $calendar->getName());
                            $myCol++;
                        }
                        $sheet->getStyle($myCol.$rowPos)
                            ->getNumberFormat() 
                            ->setFormatCode( 
                            \PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_DATE_DATETIME 
                            ); 
                        // Convert to an Excel date/time 
                        $excelStartDate= \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel( 
                                          $startDate );  
                        $sheet->setCellValue($myCol++.$rowPos, $excelStartDate);
                        if ($printEND)
                        {
                            $sheet->getStyle($myCol.$rowPos)
                                ->getNumberFormat() 
                                ->setFormatCode( 
                                \PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_DATE_DATETIME 
                                ); 
                            // Convert to an Excel date/time 
                            $excelEndDate = \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel( 
                                              $endDate );  
                            $sheet->setCellValue($myCol++.$rowPos, $excelEndDate);
                        }
                        ctSetText($sheet, $myCol++.$rowPos, $title);
                        ctSetText($sheet, $myCol++.$rowPos, $remarks);
                        // The description is Markdown; rich text runs do not inherit the
                        // row's font color, so colored legend rows pass it explicitly
                        $infoCol = $myCol;
                        CtMarkdownToRichText::writeCell($sheet, $myCol++.$rowPos, $moreInfos,
                            ($printLegende && $useColors)
                                ? aschild\PDFCalendarBuilder\ColorNames::html2html(getContrastColor($calendar->getColor()), false)
                                : null);

                        if ($link != null) {
                            ctSetText($sheet, $myCol.$rowPos, $link);
                            if (ctIsWebUrl($link)) {
                                $sheet->getCell($myCol.$rowPos)->getHyperlink()->setUrl($link)->setTooltip("Link öffnen");
                            }
                        }
                        $myCol++;
                        if ($address != null) {
                            ctSetText($sheet, $myCol.$rowPos, makeAddressString($address));
                        }
                        $myCol++;
                        ctSetText($sheet, $myCol++.$rowPos, formatTagNames($entry));
                        if ($image != null) {
                            ctSetText($sheet, $myCol.$rowPos, $image);
                            if (ctIsWebUrl($image)) {
                                $sheet->getCell($myCol.$rowPos)->getHyperlink()->setUrl($image)->setTooltip("Click to download image");
                            }
                        }
                        if ($sheet->getStyle($infoCol.$rowPos)->getAlignment()->getWrapText()) {
                            // Multi-line description: align the other cells of the row at the top
                            $sheet->getStyle("A".$rowPos.":".$myCol.$rowPos)->getAlignment()
                                ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP);
                        }
                        if ($printLegende )
                        {
                            if ($useColors) {
                                $sheet->getStyle("A".$rowPos.":".$myCol.$rowPos)->getFont()->getColor()->
                                        setARGB(aschild\PDFCalendarBuilder\ColorNames::html2html(getContrastColor($calendar->getColor()), false));                            
                                $sheet->getStyle("A".$rowPos.":".$myCol.$rowPos)->getFill()->
                                        setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->
                                        getStartColor()->
                                        setARGB(aschild\PDFCalendarBuilder\ColorNames::html2html($calendar->getColor(), false));
                            }
                        }
                        else if ($multiMonth)
                        {
                            if ($startDate->format("m") % 2 == 0)
                            {
                                if ($useColors) {
                                    $sheet->getStyle("A".$rowPos.":".$myCol.$rowPos)->getFill()->
                                            setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->
                                            getStartColor()->
                                            setRGB($excelEvenBGColor);
                                }
                            }
                        }
                        $rowPos++;
                    }
                }
            }

            if ($resEntries != null)
            {
                foreach ($resEntries as $entry) {
                    //var_dump($entry);
                    $resource  = $visibleResources->getResource($entry->getResourceID());
                    $startDate = $entry->getStartDate();
                    $endDate = $entry->getEndDate();
                    $title     = $entry->getTitle();
                    $remarks   = $entry->getRemarks();
                    if ($remarks != null && strlen(trim($remarks)) > 0) {
                        $title = $title.' ('.$remarks.')';
                    }
                    if ($buildPDF)
                    {
                        $cal->addEntry($startDate, $endDate, $title);
                    }
                    else
                    {
                        $myCol= 'A';
                        if ($printLegende)
                        {
                            ctSetText($sheet, $myCol++.$rowPos, $resource->getDescription());
                        }
                        // Set the number format mask so that the excel timestamp  
                        // will be displayed as a human-readable date/time 
                        $sheet->getStyle($myCol.$rowPos)
                            ->getNumberFormat() 
                            ->setFormatCode( 
                            \PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_DATE_DATETIME 
                            ); 
                        // Convert to an Excel date/time 
                        $excelStartDate = \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel( 
                                          $startDate );  
                        $sheet->setCellValue($myCol++.$rowPos, $excelStartDate);
                        if ($printEND)
                        {
                            // Set the number format mask so that the excel timestamp  
                            // will be displayed as a human-readable date/time 
                            $sheet->getStyle($myCol.$rowPos) 
                                ->getNumberFormat() 
                                ->setFormatCode( 
                                \PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_DATE_DATETIME
                                ); 
                            // Convert to an Excel date/time 
                            $excelEndDate = \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel( 
                                              $endDate );  
                            $sheet->setCellValue($myCol++.$rowPos, $excelEndDate);
                        }
                        ctSetText($sheet, $myCol++.$rowPos, $title);
                        ctSetText($sheet, $myCol++.$rowPos, $remark);
                        ctSetText($sheet, $myCol++.$rowPos, var_export($entry, true));
                        $rowPos++;
                    }
                }
            }
            
            if ($buildPDF)
            {
                $cal->buildCalendar();
                $cal->writeTimestamp("@".date('d.m.Y H:i'), round($cal->getPageWidth()-105), 10, 100);
            }
            else
            {
                $sheet->setCellValue('A'.$rowPos, "@".date('d.m.Y H:i'));
            }
        }
        if ($buildPDF)
        {
            $cal->Output("calendar-".$fileSuffix.".pdf", "I");
        }
        else
        {
            $writer = new Xlsx($cal);
            header('Content-Type:vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition:attachment;filename="'."calendar-".$fileSuffix.'.xlsx"');
            header('Cache-Control:max-age=0');
            $writer->save('php://output');
        }
    }
    else
    { ?>
<!doctype html>
<html>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
        <title>Calendarbuilder login</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    </head>
    <body>
        <div class="container">
            <h1>CT Calendarbuilder</h1>
            <h2>Keine Kalender und keine Resource ausgewählt</h2>
            <div class="alert alert-danger" role="alert">
            Nicht's zum generieren gefunden
            </div>
            <div>
                <a href="index.php" class="btn btn-primary">Zum Login</a>
            </div>
        </div>
    </body>
</html>
<?php        
    }
}
catch (Exception $e)
{
    $errorMessage= $e->getMessage();
    $hasError= true;
    // Errors the user can correct keep the login, anything else ends the session
    $isUserError= $e instanceof UserInputException;
    if (!$isUserError) {
        ctLogout();
    }
?>    
<!doctype html>
<html>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
        <title>Calendarbuilder login</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
		<link rel="icon" type="image/png" href="favicon.png">
    </head>
    <body>
        <div class="container">
            <h1>CT Calendarbuilder</h1>
            <h2>Fehler</h2>
            <div class="alert alert-danger" role="alert">
            Error: <?= h($errorMessage) ?>
            </div>
            <div>
                <?php if ($isUserError) { ?>
                <a href="javascript:history.back()" class="btn btn-primary">Zurück</a>
                <?php } ?>
                <a href="index.php" class="btn btn-secondary">Zum Login</a>
            </div>
        </div>
    </body>
</html>
<?php } 


function invertColor($hex) {
    $hex = str_replace('#', '', $hex);
    if (strlen($hex) !== 6) {
        return '#000000';
    }
    $new = '';
    for ($i = 0; $i < 3; $i++) {
        $rgbDigits = 255 - hexdec(substr($hex, (2 * $i), 2));
        $hexDigits = ($rgbDigits < 0) ? 0 : dechex($rgbDigits);
        $new .= (strlen($hexDigits) < 2) ? '0' . $hexDigits : $hexDigits;
    }
    return '#' . $new;
}


/**
 * Filter cal entries, depedning on public/private setting
 * 
 * @param type $calEntries array with clendar entries
 * @param type $showPublic
 * @param type $showPrivate
 */
function filterPublicPrivate($calEntries, $showPublic, $showPrivate) {
   $retVal= [];
   foreach($calEntries as $entry) {
       if ($entry->getIsInternal() && $showPrivate) {
           array_push($retVal, $entry);
       }
       if (!$entry->getIsInternal() && $showPublic) {
           array_push($retVal, $entry);
       }
   }
   return $retVal;
}

/**
 * Filter calendar entries by tags
 * If no tags are selected, all entries are returned
 * If tags are selected, only entries with at least one matching tag are returned
 *
 * @param array $calEntries array with calendar entries
 * @param array $selectedTagIds array of selected tag IDs
 * @return array filtered calendar entries
 */
function filterByTags($calEntries, $selectedTagIds) {
    if (empty($selectedTagIds)) {
        return $calEntries; // No filter when no tags selected
    }
    $retVal = [];
    foreach ($calEntries as $entry) {
        $entryTags = $entry->getTags() ?? [];
        foreach ($entryTags as $tag) {
            if (in_array($tag->getId(), $selectedTagIds)) {
                array_push($retVal, $entry);
                break; // Include if ANY selected tag matches
            }
        }
    }
    return $retVal;
}

/**
 * Format the tag names of an appointment as a comma separated string
 * Returns an empty string when the appointment has no tags
 *
 * @param object $entry calendar entry
 * @return string comma separated tag names
 */
function formatTagNames($entry) {
    $names= [];
    foreach ($entry->getTags() ?? [] as $tag) {
        array_push($names, $tag->getName());
    }
    return implode(', ', $names);
}

function makeAddressString($address) {
    $retVal= "";
    if ($address != null) {
        $retVal.= $address->getMeetingAt();
        if ($address->getStreet() != null) {
            $retVal.= "\n".$address->getStreet();
        }
        if ($address->getAddition() != null) {
            $retVal.= "\n".$address->getAddition();
        }
        if ($address->getZip() != null) {
            $retVal.= "\n".$address->getZip();
        }
        if ($address->getCity() != null) {
            $retVal.= " ".$address->getCity();
        }
        if ($address->getCountry() != null) {
            $retVal.= "\n".$address->getCountry();
        }
    }
    return $retVal;
}