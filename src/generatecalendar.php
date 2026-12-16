<?php
require __DIR__.'/vendor/autoload.php';
require __DIR__.'/common.php';
require __DIR__.'/markdown.php';

use \CTApi\Models\Calendars\Calendar\CalendarRequest;
use \CTApi\Models\Calendars\Appointment\AppointmentRequest;
use \CTApi\Models\Calendars\Resource\ResourceBookingsRequest;
use \CTApi\Models\Calendars\Resource\ResourceRequest;
use \CTApi\Models\Common\Tag\TagRequest;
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
$resourceColor= '#d9d9d9';      // Background color of resource bookings (resources have no color)
$bookingStatusIds= [1, 2];      // Booking status: 1 = waiting for confirmation, 2 = confirmed
$paperFormats= ['A5', 'A4', 'A3', 'A2'];

$buildPDF= !isset($_REQUEST['outputFormatXLSX']);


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

    // Selected resources, keyed by ID; only resources the user can see are accepted
    $outputResources= array();
    foreach (ResourceRequest::all() as $resource) {
        if (isset($_POST['RES_'.$resource->getId()])) {
            $outputResources[(string)$resource->getId()]= $resource;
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
    
    if (count($outputCalendars) + count($outputResources) > 0)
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

            // Get calendar entries and resource bookings for the month
            $fromDate= $startDate->format("Y-m-d");
            $toDate= $endDate->format("Y-m-d");
            $calEntries= [];
            if (count($outputCalendars) > 0)
            {
                $calEntries= AppointmentRequest::forCalendars($outputCalendarsIDS)->where('from', $fromDate)
                    ->where('to', $toDate)
                    ->includeTags()
                    ->get();

                $calEntries= filterPublicPrivate($calEntries, $showPublic, $showPrivate);
                $calEntries= filterByTags($calEntries, $selectedTagIds);
            }
            $bookings= [];
            if (count($outputResources) > 0)
            {
                $bookings= ResourceBookingsRequest::forResources(array_keys($outputResources))
                    ->where('from', $fromDate)
                    ->where('to', $toDate)
                    ->where('status_ids', $bookingStatusIds)
                    ->get();
            }

            // A single calendar or resource names the output and needs no legend
            $singleSelection= count($outputCalendars) + count($outputResources) == 1;
            if ($singleSelection) {
                $caption      = count($outputCalendars) == 1 ? $outputCalendars[0]->getName()
                                                             : reset($outputResources)->getName();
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
                    $cal->setResizeRowHeightsIfNeeded(true);
                    $cal->setShrinkFontSizeIfNeeded(true);
                    $cal->setMargins(5,5,5,5);
                    $cal->setPrintEndTime($printEND);
                    // Days with more than 100 entries (library default) end with this box
                    $cal->setMoreEntriesText('Weitere Termine...');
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
                foreach ($outputCalendars as $thisCal) {
                    if ($useColors) {
                        $cal->addCategory($thisCal->getId(), $thisCal->getName(), getContrastColor($thisCal->getColor()),
                            $thisCal->getColor());
                    } else {
                        $cal->addCategory($thisCal->getId(), $thisCal->getName(), '#ffffff',
                            '#000000');
                    }
                }
                if (count($outputResources) > 0) {
                    // All resources share one color; each booking title starts with its resource name
                    if ($useColors) {
                        $cal->addCategory('resources', 'Ressourcen', getContrastColor($resourceColor), $resourceColor);
                    } else {
                        $cal->addCategory('resources', 'Ressourcen', '#ffffff', '#000000');
                    }
                }
                $cal->printCategories();
            }

            $rows= array_merge(
                appointmentRows($calEntries),
                bookingRows($bookings, $outputResources, $resourceColor, !$singleSelection)
            );
            // Chronological order across calendars and resources (usort is stable)
            usort($rows, fn($a, $b) => $a['start'] <=> $b['start']);

            foreach ($rows as $row) {
                $startDate = $row['start'];
                $endDate   = $row['end'];
                $title     = $row['title'];
                $remarks   = $row['remarks'];
                $rowColor  = $row['color'];
                if ($buildPDF)
                {
                    if ($remarks != null && strlen(trim($remarks)) > 0) {
                        $title = $title.' ('.$remarks.')';
                    }
                    if ($showTags && strlen($row['tags']) > 0) {
                        $title = $title.' ['.$row['tags'].']';
                    }
                    if ($useColors) {
                        $cal->addEntry($startDate, $endDate, $title, getContrastColor($rowColor), $rowColor);
                    } else {
                        $cal->addEntry($startDate, $endDate, $title, '#000000', '#ffffff');
                    }
                }
                else
                {
                    $myCol= 'A';
                    if ($printLegende)
                    {
                        ctSetText($sheet, $myCol.$rowPos, $row['legend']);
                        $myCol++;
                    }
                    $sheet->getStyle($myCol.$rowPos)
                        ->getNumberFormat()
                        ->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_DATE_DATETIME);
                    // Convert to an Excel date/time
                    $sheet->setCellValue($myCol++.$rowPos, \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($startDate));
                    if ($printEND)
                    {
                        $sheet->getStyle($myCol.$rowPos)
                            ->getNumberFormat()
                            ->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_DATE_DATETIME);
                        $sheet->setCellValue($myCol++.$rowPos, \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($endDate));
                    }
                    ctSetText($sheet, $myCol++.$rowPos, $title);
                    ctSetText($sheet, $myCol++.$rowPos, $remarks);
                    // The description is Markdown; rich text runs do not inherit the
                    // row's font color, so colored legend rows pass it explicitly
                    $infoCol = $myCol;
                    CtMarkdownToRichText::writeCell($sheet, $myCol++.$rowPos, $row['info'],
                        ($printLegende && $useColors)
                            ? aschild\PDFCalendarBuilder\ColorNames::html2html(getContrastColor($rowColor), false)
                            : null);

                    $link = $row['link'];
                    if ($link != null) {
                        ctSetText($sheet, $myCol.$rowPos, $link);
                        if (ctIsWebUrl($link)) {
                            $sheet->getCell($myCol.$rowPos)->getHyperlink()->setUrl($link)->setTooltip("Link öffnen");
                        }
                    }
                    $myCol++;
                    if ($row['address'] !== '') {
                        ctSetText($sheet, $myCol.$rowPos, $row['address']);
                    }
                    $myCol++;
                    ctSetText($sheet, $myCol++.$rowPos, $row['tags']);
                    $image = $row['image'];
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
                    if ($printLegende)
                    {
                        if ($useColors) {
                            $sheet->getStyle("A".$rowPos.":".$myCol.$rowPos)->getFont()->getColor()->
                                    setARGB(aschild\PDFCalendarBuilder\ColorNames::html2html(getContrastColor($rowColor), false));
                            $sheet->getStyle("A".$rowPos.":".$myCol.$rowPos)->getFill()->
                                    setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->
                                    getStartColor()->
                                    setARGB(aschild\PDFCalendarBuilder\ColorNames::html2html($rowColor, false));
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
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="calendar-'.$fileSuffix.'.xlsx"');
            header('Cache-Control: max-age=0');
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
catch (Throwable $e)
{
    // Throwable, not Exception: e.g. range_from[]=x is a TypeError in createFromFormat()
    $errorMessage= ctPublicErrorMessage($e);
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



/**
 * ChurchTools date string (UTC, ISO 8601) as local DateTime
 */
function ctLocalDateTime(?string $value): DateTime
{
    $date = new DateTime((string)$value);
    $date->setTimezone(new DateTimeZone('Europe/Zurich'));
    return $date;
}

/**
 * Appointments as output rows (see bookingRows() for the keys)
 */
function appointmentRows(array $calEntries): array
{
    $rows = [];
    foreach ($calEntries as $entry) {
        $calendar = $entry->getCalendar();
        $rows[] = [
            'start'   => ctLocalDateTime($entry->getStartDate()),
            'end'     => ctLocalDateTime($entry->getEndDate()),
            'legend'  => $calendar->getName(),
            'color'   => $calendar->getColor(),
            'title'   => (string)$entry->getCaption(),
            'remarks' => $entry->getNote(),
            'info'    => $entry->getInformation(),
            'link'    => $entry->getLink(),
            'address' => makeAddressString($entry->getAddress()),
            'tags'    => formatTagNames($entry),
            'image'   => ($entry->getImage() != null) ? $entry->getImage()->getFileUrl() : '',
        ];
    }
    return $rows;
}

/**
 * Resource bookings as output rows. The title is "<resource>: <caption>" unless the
 * resource is the only selection (it is then the title of the output); bookings that
 * still wait for confirmation are marked.
 *
 * @param array  $bookings          ResourceBooking models
 * @param array  $outputResources   selected resources, keyed by ID
 * @param string $resourceColor     background color of all bookings
 * @param bool   $prefixResource    put the resource name in front of the caption
 */
function bookingRows(array $bookings, array $outputResources, string $resourceColor, bool $prefixResource): array
{
    $rows = [];
    foreach ($bookings as $booking) {
        $resourceId = $booking->getResource()?->getId();
        if ($resourceId !== null && !isset($outputResources[(string)$resourceId])) {
            continue; // The API filters by resource_ids already; never show unselected resources
        }
        $resourceName = ($resourceId !== null)
            ? $outputResources[(string)$resourceId]->getName()
            : 'Ressource';
        $title = (string)$booking->getCaption();
        if ($prefixResource) {
            $title = $resourceName.': '.$title;
        }
        if ((string)$booking->getStatusId() === '1') {
            $title .= ' (unbestätigt)';
        }
        $rows[] = [
            'start'   => ctLocalDateTime($booking->getStartDate()),
            'end'     => ctLocalDateTime($booking->getEndDate()),
            'legend'  => $resourceName,
            'color'   => $resourceColor,
            'title'   => $title,
            'remarks' => $booking->getNote(),
            'info'    => null,
            'link'    => null,
            'address' => (string)$booking->getLocation(),
            'tags'    => '',
            'image'   => '',
        ];
    }
    return $rows;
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