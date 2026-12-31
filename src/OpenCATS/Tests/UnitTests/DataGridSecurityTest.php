<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once './constants.php';
require_once './lib/DataGrid.php';
@require_once './lib/CATSUtility.php';

class DataGridSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        $_REQUEST = $_GET = array();
        $_SESSION['CATS'] = new class {
            public $access = ACCESS_LEVEL_READ;
            public $careerPortal = false;
            public function getAccessLevel($permission) { return $this->access; }
            public function hasUserCategory($category) { return $category === 'careerportal' && $this->careerPortal; }
        };
    }

    public static function invalidIdentifiers(): array
    {
        return array(
            array('SplFileObject:/tmp/grid-security-test'),
            array('candidates:SplFileObject'),
            array('../candidates:candidatesListByViewDataGrid'),
            array('candidates:candidatesListByViewDataGrid:1'),
            array('candidates:candidatesSavedListByViewDataGrid:0'),
            array('candidates:candidatesSavedListByViewDataGrid:1:extra')
        );
    }

    #[DataProvider('invalidIdentifiers')]
    public function testUnlistedClassesAndInvalidIdentifiersAreRejected($identifier): void
    {
        $this->expectException(InvalidArgumentException::class);
        DataGrid::get($identifier, array());
    }

    public function testDeniedModuleIsRejectedBeforeConstruction(): void
    {
        $_SESSION['CATS']->access = 0;
        $this->expectException(InvalidArgumentException::class);
        DataGrid::get('candidates:candidatesListByViewDataGrid', array());
    }

    public function testCareerPortalAccountCannotSelectInternalGrid(): void
    {
        $_SESSION['CATS']->careerPortal = true;
        $this->expectException(InvalidArgumentException::class);
        DataGrid::get('home:CallsDataGrid', array());
    }

    public function testAlternateRequestRejectsMalformedParametersAndClass(): void
    {
        $_REQUEST = array('i' => 'candidates:SplFileObject', 'p' => '{}');
        self::assertNull(DataGrid::getFromRequest());
        $_REQUEST = array('i' => 'candidates:candidatesListByViewDataGrid', 'p' => 'null');
        self::assertNull(DataGrid::getFromRequest());
    }

    public function testUnrelatedRequestStringIsEncodedAsQueryData(): void
    {
        $_REQUEST['unrelatedRequestString'] = 'm=candidates&marker="<test>&a=listByView';
        $grid = (new ReflectionClass(DataGridSecurityFixture::class))->newInstanceWithoutConstructor();
        $instance = new ReflectionProperty(DataGrid::class, '_instanceName');
        $instance->setValue($grid, 'candidates:candidatesListByViewDataGrid');
        $method = new ReflectionMethod(DataGrid::class, '_getUnrelatedRequestString');
        $query = $method->invoke($grid);
        self::assertStringContainsString('marker=%22%3Ctest%3E', $query);
        self::assertStringNotContainsString('"<test>', $query);
    }

    public function testFilterScriptKeepsRequestValueInEncodedUrl(): void
    {
        $_REQUEST['unrelatedRequestString'] = "m=candidates&probe='</script><img src=x>";
        $grid = (new ReflectionClass(DataGrid::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(DataGrid::class, '_instanceName'))
            ->setValue($grid, 'candidates:candidatesListByViewDataGrid');
        (new ReflectionProperty(DataGrid::class, '_parameters'))
            ->setValue($grid, array('rangeStart' => 0, 'maxResults' => 15));
        ob_start();
        try
        {
            $grid->_getApplyFilterFunctionDefinition();
            $script = ob_get_contents();
        }
        finally
        {
            ob_end_clean();
        }
        self::assertStringContainsString('probe=%27%3C%2Fscript%3E', $script);
        self::assertStringNotContainsString('</script><img', $script);
    }

    public function testControlLinkEncodesHtmlAttribute(): void
    {
        $_REQUEST['unrelatedRequestString'] = 'm=candidates&probe="<img src=x>';
        $grid = (new ReflectionClass(DataGridSecurityFixture::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(DataGrid::class, '_instanceName'))
            ->setValue($grid, 'candidates:candidatesListByViewDataGrid');
        $link = (new ReflectionMethod(DataGrid::class, '_makeControlLink'))
            ->invoke($grid, array('rangeStart' => 0));
        self::assertStringContainsString('probe=%22%3Cimg', $link);
        self::assertStringContainsString('&amp;probe=', $link);
        self::assertStringNotContainsString('"<img', $link);
    }
}

class DataGridSecurityFixture extends DataGrid
{
    public $globalStyle = '';
}
